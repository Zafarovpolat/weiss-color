<?php
/**
 * Мост между оформлением заказа темы и официальным плагином «СДЭК для
 * WooCommerce».
 *
 * Сам мост ничего не считает: тарифы, сроки и пункты выдачи отдаёт плагин
 * (класс \Cdek\Model\Tariff и метод доставки official_cdek). Задача файла —
 * переключить кастомное оформление темы на эти данные:
 *   - оставить в списке только СДЭК и самовывоз;
 *   - пересчитать способы при смене города (штатный AJAX WooCommerce);
 *   - показать выбор ПВЗ для тарифов «до склада»;
 *   - не дать оформить заказ без выбранного ПВЗ или без города.
 *
 * Всё выключено по умолчанию: нужна опция weiss_cdek_checkout = yes и
 * активный плагин. Пока их нет, оформление работает по статичной паре
 * «самовывоз / курьер» (см. woocommerce/checkout/form-checkout.php).
 *
 * Чего не хватает для запуска: логин и пароль ЛК СДЭК, номер и дата
 * договора, код тарифа по умолчанию, город и адрес склада отправки,
 * габариты упаковки, признак тестового режима.
 */
defined( 'ABSPATH' ) || exit;

function weiss_cdek_checkout_enabled() {
	return 'yes' === get_option( 'weiss_cdek_checkout', 'no' ) && class_exists( '\Cdek\Model\Tariff' );
}

/* Опцию включили, а плагина нет — менеджер должен это увидеть, иначе
   оформление молча уходит на статичные способы доставки и никто не замечает. */
add_action( 'admin_notices', function () {
	if ( 'yes' !== get_option( 'weiss_cdek_checkout', 'no' ) || class_exists( '\Cdek\Model\Tariff' ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>СДЭК:</strong> интеграция включена, но плагин «СДЭК для WooCommerce» не активен. Оформление заказа пока работает по статичным способам доставки.</p></div>';
} );

function weiss_cdek_rate_needs_office( $rate ) {
	$meta = $rate->get_meta_data();
	return 'official_cdek' === $rate->get_method_id() && in_array( (int) ( $meta[\Cdek\MetaKeys::TARIFF_MODE] ?? 0 ), \Cdek\Model\Tariff::listOfficeDeliveryModes(), true );
}

/**
 * В оформлении остаются только тарифы СДЭК и самовывоз.
 *
 * Порядок фильтров важен и держится на приоритетах: shipping.php (prio 20)
 * проставляет стоимость flat_rate из таблицы регионов, этот фильтр (prio 30)
 * затем выбрасывает flat_rate из списка. При выключенной интеграции второй
 * фильтр не работает и таблица регионов остаётся в силе. Если поменять
 * приоритеты местами, стоимость посчитается уже после отбрасывания тарифа —
 * не переносите эти два хука (замечание аудита C1).
 */
add_filter( 'woocommerce_package_rates', function ( $rates ) {
	if ( weiss_cdek_checkout_enabled() ) {
		return array_filter( $rates, static function ( $rate ) {
			return in_array( $rate->get_method_id(), array( 'official_cdek', 'local_pickup' ), true );
		} );
	}
	return $rates;
}, 30 );

add_action( 'woocommerce_checkout_update_order_review', function ( $serialized ) {
	if ( ! weiss_cdek_checkout_enabled() ) {
		return;
	}
	parse_str( $serialized, $fields );
	$destination = array();
	foreach ( array( 'country', 'state', 'city', 'postcode' ) as $part ) {
		$value = $fields[ 'billing_' . $part ] ?? '';
		$destination[] = is_string( $value ) ? wc_clean( $value ) : '';
	}
	$key = wp_json_encode( $destination );
	if ( WC()->session->get( 'weiss_cdek_destination' ) !== $key ) {
		WC()->session->set( 'official_cdek_office_code', '' );
		WC()->session->set( 'weiss_cdek_destination', $key );
	}
} );

add_filter( 'woocommerce_update_order_review_fragments', function ( $fragments ) {
	if ( ! weiss_cdek_checkout_enabled() ) {
		return $fragments;
	}
	$packages = WC()->shipping()->get_packages();
	$chosen = WC()->session->get( 'chosen_shipping_methods', array() );
	ob_start();
	?>
	<div id="weiss-cdek-rates">
		<?php if ( 1 !== count( $packages ) || empty( $packages[0]['rates'] ) ) : ?>
			<p>Нет доступных способов доставки для этого адреса.</p>
		<?php else : ?>
			<?php foreach ( $packages[0]['rates'] as $id => $rate ) : ?>
				<?php if ( ! in_array( $rate->get_method_id(), array( 'official_cdek', 'local_pickup' ), true ) ) { continue; } ?>
				<?php $selected = ( $chosen[0] ?? '' ) === $id; ?>
				<div>
					<label>
						<input type="radio" class="shipping_method" name="shipping_method[0]" value="<?php echo esc_attr( $id ); ?>" data-office="<?php echo weiss_cdek_rate_needs_office( $rate ) ? 'yes' : 'no'; ?>" <?php checked( $selected ); ?>>
						<?php echo esc_html( $rate->get_label() ); ?>: <?php echo wp_kses_post( wc_price( (float) $rate->get_cost() + (float) $rate->get_shipping_tax() ) ); ?>
					</label>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>
	</div>
	<?php
	$fragments['#weiss-cdek-rates'] = ob_get_clean();
	ob_start();
	?>
	<div id="weiss-cdek-office">
		<?php if ( 1 === count( $packages ) && isset( $packages[0]['rates'][ $chosen[0] ?? '' ] ) ) : ?>
			<?php do_action( 'woocommerce_after_shipping_rate', $packages[0]['rates'][ $chosen[0] ], 0 ); ?>
		<?php endif; ?>
	</div>
	<?php
	$fragments['#weiss-cdek-office'] = ob_get_clean();
	$fragments['weiss_cdek_shipping'] = WC()->cart->get_cart_shipping_total();
	$fragments['weiss_cdek_total'] = WC()->cart->get_total();
	$fragments['weiss_cdek_selected'] = (string) ( $chosen[0] ?? '' );
	return $fragments;
} );

add_filter( 'woocommerce_checkout_fields', function ( $fields ) {
	if ( ! weiss_cdek_checkout_enabled() ) {
		return $fields;
	}
	// WooCommerce validates the selected shipping rate after recalculation.
	$fields['billing']['billing_address_1']['required'] = false;
	return $fields;
}, 30 );

add_action( 'woocommerce_after_checkout_validation', function ( $data, $errors ) {
	if ( ! weiss_cdek_checkout_enabled() || ! WC()->cart->needs_shipping() ) {
		return;
	}
	$packages = WC()->shipping()->get_packages();
	$method = is_array( $data['shipping_method'] ?? null ) ? ( $data['shipping_method'][0] ?? '' ) : '';
	$chosen = WC()->session->get( 'chosen_shipping_methods', array() );
	$rate = is_string( $method ) ? ( $packages[0]['rates'][ $method ] ?? null ) : null;
	if ( 1 !== count( $packages ) || ! $rate || ( $chosen[0] ?? '' ) !== $method || ! in_array( $rate->get_method_id(), array( 'official_cdek', 'local_pickup' ), true ) ) {
		$errors->add( 'weiss_shipping', 'Выберите доступный способ доставки и попробуйте снова.' );
		return;
	}
	if ( 'official_cdek' !== $rate->get_method_id() ) {
		return;
	}
	if ( empty( $data['billing_city'] ) ) {
		$errors->add( 'weiss_cdek_city', 'Укажите город доставки.' );
	}
	if ( weiss_cdek_rate_needs_office( $rate ) ) {
		$meta = $rate->get_meta_data();
		$office = isset( $_POST['office_code'] ) && is_string( $_POST['office_code'] ) ? wc_clean( wp_unslash( $_POST['office_code'] ) ) : ''; // Validated by WooCommerce's checkout nonce.
		if ( '' === $office || $office !== ( $meta[\Cdek\MetaKeys::OFFICE_CODE] ?? '' ) ) {
			$errors->add( 'weiss_cdek_office', 'Выберите пункт выдачи СДЭК и дождитесь пересчёта.' );
		}
	} elseif ( empty( $data['billing_address_1'] ) || ! ( isset( $_POST['weiss_house'] ) && is_string( $_POST['weiss_house'] ) && '' !== trim( wc_clean( wp_unslash( $_POST['weiss_house'] ) ) ) ) ) {
		$errors->add( 'weiss_cdek_address', 'Укажите улицу и номер дома.' );
	}
}, 20, 2 );
