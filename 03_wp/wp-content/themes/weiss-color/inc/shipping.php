<?php
/**
 * Доставка по регионам (ТЗ, п.7.4–7.5). Тарифы ведутся одной таблицей
 * в панели: регион | стоимость | срок. Стоимость известна до оплаты;
 * если тарифа для региона нет, заказ оформляется как заявка на расчёт —
 * деньги не списываются, менеджер присылает итог и ссылку на оплату.
 */

/** Тарифная таблица по умолчанию — из макета М01 и согласованных условий. */
function weiss_delivery_tariffs_default() {
	return implode( "\n", array(
		'Москва и Московская область|0|1–2 дня',
		'Санкт-Петербург и Ленинградская область|300|2–4 дня',
		'Тверская область|400|3–5 дней',
		'Тульская область|400|3–5 дней',
		'Другой регион||уточняется',
	) );
}

/**
 * Проверка таблицы тарифов перед сохранением. Раньше принималось всё:
 * «abc» превращалось в бесплатную доставку, «-500» уменьшал итог заказа
 * (замечание 66).
 *
 * @return array Список сообщений об ошибках; пустой — таблица корректна.
 */
function weiss_delivery_tariffs_errors( $raw ) {
	$errors = array();
	$seen   = array();

	foreach ( preg_split( '/\R/u', (string) $raw ) as $index => $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}

		$parts  = array_map( 'trim', explode( '|', $line ) );
		$region = $parts[0];
		if ( '' === $region ) {
			$errors[] = 'Строка ' . ( $index + 1 ) . ': пустой регион.';
			continue;
		}
		if ( isset( $seen[ $region ] ) ) {
			$errors[] = 'Строка ' . ( $index + 1 ) . ': регион «' . $region . '» уже указан выше.';
		}
		$seen[ $region ] = true;

		foreach ( array( 1 => 'стоимость', 3 => 'порог бесплатной доставки' ) as $field => $label ) {
			$value = isset( $parts[ $field ] ) ? trim( str_replace( ',', '.', $parts[ $field ] ) ) : '';
			if ( '' !== $value && ( ! is_numeric( $value ) || (float) $value < 0 ) ) {
				$errors[] = 'Строка ' . ( $index + 1 ) . ': ' . $label . ' — нужно число не меньше нуля или пустое поле.';
			}
		}
	}

	return $errors;
}

/**
 * Разобранная таблица: «Регион» => array( cost => float|null, term => строка ).
 * Пустая стоимость означает «рассчитает менеджер», а не бесплатную доставку.
 * Пока Заказчик не передал тарифы, действует демо-таблица без цен и сроков:
 * заказ оформляется заявкой на расчёт, деньги не списываются (ТЗ 7.5).
 */
function weiss_delivery_tariffs() {
	static $map = null;
	if ( null !== $map ) {
		return $map;
	}

	$raw  = (string) get_option( 'weiss_delivery_tariffs', '' );
	$demo = '' === trim( $raw );
	if ( $demo ) {
		$raw = weiss_delivery_tariffs_default();
	}

	$map = array();
	foreach ( preg_split( '/\R/u', $raw ) as $line ) {
		$parts = array_map( 'trim', explode( '|', $line ) );
		if ( '' === $parts[0] ) {
			continue;
		}

		$cost_raw = isset( $parts[1] ) ? str_replace( ',', '.', trim( $parts[1] ) ) : '';
		$free_raw = isset( $parts[3] ) ? str_replace( ',', '.', trim( $parts[3] ) ) : '';
		$cost     = ( ! $demo && '' !== $cost_raw && is_numeric( $cost_raw ) && (float) $cost_raw >= 0 ) ? (float) $cost_raw : null;
		$free     = ( ! $demo && '' !== $free_raw && is_numeric( $free_raw ) && (float) $free_raw >= 0 ) ? (float) $free_raw : null;

		$map[ $parts[0] ] = array(
			'cost'      => $cost,
			'term'      => $demo ? '' : ( isset( $parts[2] ) ? $parts[2] : '' ),
			'free_from' => $free,
		);
	}

	return $map;
}

/** Тариф региона; неизвестный регион считается регионом без тарифа. */
function weiss_delivery_tariff( $region ) {
	$tariffs = weiss_delivery_tariffs();
	return isset( $tariffs[ $region ] ) ? $tariffs[ $region ] : array( 'cost' => null, 'term' => '', 'free_from' => null );
}

/**
 * Доставка в корзине (ТЗ 7.2): до оформления регион может быть неизвестен.
 * Тогда честно показываем «рассчитывается при оформлении», а не бесплатную
 * доставку. Порог и срок берутся из таблицы тарифов, а не из шаблона.
 */
function weiss_cart_delivery_info( $cart = null ) {
	$cart = $cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );

	$region = '';
	if ( function_exists( 'WC' ) && WC()->customer ) {
		$region = (string) ( WC()->customer->get_shipping_state() ?: WC()->customer->get_billing_state() );
	}

	$subtotal = $cart ? (float) $cart->get_subtotal() : 0;
	$discount = $cart ? (float) $cart->get_discount_total() : 0;
	$goods    = max( 0, $subtotal - $discount );

	$info = array(
		'region'    => $region,
		'label'     => 'Рассчитывается при оформлении',
		'term'      => 'Стоимость и срок доставки зависят от региона — точные условия появятся при оформлении заказа.',
		'free_from' => null,
		'free_left' => null,
	);

	if ( '' === $region ) {
		$shipping = $cart ? (float) $cart->get_shipping_total() : 0;
		if ( $shipping > 0 ) {
			$info['label'] = weiss_price_number( $shipping ) . ' ₽';
		}
		return $info;
	}

	$tariff = weiss_delivery_tariff( $region );

	if ( $tariff['term'] ) {
		$info['term'] = 'Доставка: ' . $tariff['term'] . '.';
	}

	if ( $tariff['free_from'] ) {
		$info['free_from'] = (float) $tariff['free_from'];
		$info['free_left'] = max( 0, $info['free_from'] - $goods );
	}

	if ( null === $tariff['cost'] ) {
		$info['label'] = 'Рассчитывается менеджером';
	} elseif ( 0.0 === (float) $tariff['cost'] || ( $info['free_from'] && $goods >= $info['free_from'] ) ) {
		$info['label'] = 'Бесплатно';
	} else {
		$info['label'] = weiss_price_number( (float) $tariff['cost'] ) . ' ₽';
	}

	return $info;
}

/**
 * Адрес и часы точки самовывоза (ТЗ 7.4, 7.6). Заполняются утверждённой
 * таблицей Заказчика в «WooCommerce → Тарифы доставки».
 */
function weiss_pickup_point() {
	return array(
		'address' => trim( (string) get_option( 'weiss_pickup_address', '' ) ),
		'hours'   => trim( (string) get_option( 'weiss_pickup_hours', '' ) ),
	);
}

/** Регион из отправленной формы или из адреса покупателя WooCommerce. */
function weiss_checkout_region() {
	if ( isset( $_POST['billing_state'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return wc_clean( wp_unslash( $_POST['billing_state'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}
	if ( function_exists( 'WC' ) && WC()->customer ) {
		return (string) WC()->customer->get_shipping_state();
	}
	return '';
}

function weiss_uses_region_tariff( $method ) {
	return 'flat_rate' === explode(':', (string) $method, 2)[0];
}

/**
 * Заявка на расчёт: выбран курьер, а тарифа для региона нет. При
 * самовывозе расчёт не нужен — адрес и стоимость не меняются.
 */
function weiss_is_quote_checkout() {
	$methods = isset( $_POST['shipping_method'] ) ? (array) wp_unslash( $_POST['shipping_method'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
	$chosen  = $methods ? (string) reset( $methods ) : '';

	/* проверяем только отправку оформления: на просмотре заказа в сессии
	   мог остаться регион из прошлой заявки */
	if ( ! $methods || ! weiss_uses_region_tariff( $chosen ) ) {
		return false;
	}

	$region = weiss_checkout_region();
	if ( '' === $region ) {
		return false;
	}

	return null === weiss_delivery_tariff( $region )['cost'];
}

/**
 * Стоимость доставки в корзине и оформлении (ТЗ 7.2, 7.4). Без этого
 * фильтра зона WooCommerce показывала 300 ₽ для любого региона, а верная
 * сумма появлялась только в момент создания заказа.
 */
add_filter( 'woocommerce_package_rates', function ( $rates, $package ) {
	$region = isset( $package['destination']['state'] ) ? (string) $package['destination']['state'] : '';

	$goods = 0;
	foreach ( $package['contents'] as $item ) {
		$goods += (float) $item['line_total'];
	}

	foreach ( $rates as $rate ) {
		if ( ! weiss_uses_region_tariff( $rate->get_method_id() ) ) {
			continue;
		}

		if ( '' === $region ) {
			$rate->set_cost( 0 );
			$rate->set_label( 'Курьерская доставка — рассчитывается при оформлении' );
			continue;
		}

		$tariff = weiss_delivery_tariff( $region );
		if ( null === $tariff['cost'] ) {
			$rate->set_cost( 0 );
			$rate->set_label( 'Курьерская доставка — расчёт после оформления' );
			continue;
		}

		$cost = (float) $tariff['cost'];
		if ( $tariff['free_from'] && $goods >= $tariff['free_from'] ) {
			$cost = 0;
		}

		$rate->set_cost( $cost );
		$rate->set_label( $cost > 0 ? 'Курьерская доставка' : 'Курьерская доставка — бесплатно' );
	}

	return $rates;
}, 20, 2 );

/**
 * Стоимость доставки заказа: цена из таблицы или 0 для заявки на расчёт.
 * Вызывается при создании заказа, чтобы сумма не зависела от браузера.
 */
add_action( 'woocommerce_checkout_create_order', function ( $order, $data ) {
	$methods = isset( $data['shipping_method'] ) ? (array) $data['shipping_method'] : array();
	$chosen  = $methods ? (string) reset( $methods ) : '';

	if ( ! weiss_uses_region_tariff( $chosen ) ) {
		$order->update_meta_data( '_weiss_shipping_quote', '0' );
		return;
	}

	$region = isset( $data['billing_state'] ) ? wc_clean( $data['billing_state'] ) : '';
	$tariff = weiss_delivery_tariff( $region );
	$quote  = null === $tariff['cost'];
	$cost   = $quote ? 0 : (float) $tariff['cost'];

	/* Порог бесплатной доставки считается от суммы товаров после скидки (ТЗ 7.3). */
	$goods = WC()->cart ? (float) WC()->cart->get_subtotal() - (float) WC()->cart->get_discount_total() : 0;
	$free  = ! $quote && $tariff['free_from'] && $goods >= $tariff['free_from'];
	if ( $free ) {
		$cost = 0;
	}

	/* Позиции доставки проставляет отдельный хук по пакетам — см.
	   woocommerce_checkout_create_order_shipping_item ниже. Если заказ
	   переиспользован из сессии и позиции в нём уже есть, повторяем то же
	   правило: полная стоимость у первого пакета, у остальных ноль. */
	$position = 0;
	foreach ( $order->get_items( 'shipping' ) as $item ) {
		$item->set_total( 0 === $position ? $cost : 0 );
		$item->set_name( 0 === $position
			? ( $quote ? 'Курьерская доставка — расчёт после оформления' : 'Курьерская доставка' )
			: 'Доставка — дополнительный пакет' );
		$item->save();
		$position++;
	}

	$order->update_meta_data( '_weiss_delivery_region', $region );
	$order->update_meta_data( '_weiss_delivery_term', $tariff['term'] );
	$order->update_meta_data( '_weiss_shipping_quote', $quote ? '1' : '0' );
	$order->update_meta_data( '_weiss_shipping_free', $free ? '1' : '0' );
	$order->update_meta_data( '_weiss_ship_cost', $quote ? '' : $cost );

	$order->calculate_totals( false );
}, 5, 2 );

/**
 * Стоимость позиции доставки — по пакету, а не всем сразу (замечание
 * аудита S2). Тарифная таблица задана на заказ, а не на пакет, поэтому
 * полная стоимость ставится первому пакету, а дополнительные идут с нулём:
 * раньше цикл по всем позициям проставлял каждому пакету полный тариф и
 * при мультискладе/СДЭК итог заказа удваивался.
 *
 * Когда появится тарификация по пакетам (СДЭК), здесь считается стоимость
 * каждого пакета отдельно — точка расширения одна.
 */
add_action( 'woocommerce_checkout_create_order_shipping_item', function ( $item, $package_key, $package, $order ) {
	if ( ! weiss_uses_region_tariff( $item->get_method_id() ) ) {
		return;
	}

	if ( 0 !== (int) $package_key ) {
		$item->set_total( 0 );
		$item->set_name( 'Доставка — дополнительный пакет' );
		return;
	}

	$region = isset( $package['destination']['state'] ) ? wc_clean( (string) $package['destination']['state'] ) : '';
	$tariff = weiss_delivery_tariff( $region );
	$quote  = null === $tariff['cost'];
	$cost   = $quote ? 0 : (float) $tariff['cost'];

	$goods = WC()->cart ? (float) WC()->cart->get_subtotal() - (float) WC()->cart->get_discount_total() : 0;
	if ( ! $quote && $tariff['free_from'] && $goods >= $tariff['free_from'] ) {
		$cost = 0;
	}

	$item->set_total( $cost );
	$item->set_name( $quote ? 'Курьерская доставка — расчёт после оформления' : 'Курьерская доставка' );
}, 10, 4 );

/**
 * «Оплата после расчёта доставки»: платёжный способ для заявки. Он не
 * показывается в обычном оформлении, а в заявке заменяет карту и счёт:
 * оплата открывается ссылкой после того, как менеджер впишет стоимость.
 *
 * Класс объявлен под class_exists (замечание аудита S1): если плагин
 * принесёт своё Weiss_Gateway_Quote, тема не упадёт с фатальной ошибкой
 * «cannot redeclare class».
 */
if ( ! class_exists( 'Weiss_Gateway_Quote' ) ) {

class Weiss_Gateway_Quote extends WC_Payment_Gateway {
	public function __construct() {
		$this->id                 = 'weiss_quote';
		$this->method_title       = 'Оплата после расчёта доставки';
		$this->method_description = 'Заявка на расчёт доставки: деньги не списываются, покупатель получает ссылку на оплату после подтверждения стоимости.';
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();
		$this->title   = $this->get_option( 'title', 'Оплата после расчёта доставки' );
		$this->enabled = $this->get_option( 'enabled', 'yes' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Поля настроек: без них в админке нельзя было снять галочку
	 * «Включить» — способ включался жёстко (замечание аудита S1).
	 * Значение по умолчанию прежнее — «включён».
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled' => array(
				'title'   => 'Включить',
				'type'    => 'checkbox',
				'label'   => 'Использовать «Оплату после расчёта доставки» для заявок',
				'default' => 'yes',
			),
			'title'   => array(
				'title'   => 'Название способа',
				'type'    => 'text',
				'default' => 'Оплата после расчёта доставки',
			),
		);
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		$order->update_meta_data( '_weiss_shipping_quote', '1' );
		$order->save();
		$order->update_status( 'on-hold', 'Заявка на расчёт доставки: оплата не списана. Менеджеру нужно указать стоимость доставки и отправить покупателю ссылку на оплату.' );

		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_order_received_url(),
		);
	}
}

}

add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
	$gateways[] = 'Weiss_Gateway_Quote';
	return $gateways;
} );

/** В обычном оформлении заявки нет; в заявке нет карты и счёта. */
add_filter( 'woocommerce_available_payment_gateways', function ( $gateways ) {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return $gateways;
	}

	if ( weiss_is_quote_checkout() ) {
		return isset( $gateways['weiss_quote'] ) ? array( 'weiss_quote' => $gateways['weiss_quote'] ) : array();
	}

	unset( $gateways['weiss_quote'] );
	return $gateways;
} );

/**
 * Ссылка на оплату для заявки: действие в карточке заказа. Менеджер
 * указывает доставку, сохраняет заказ и отправляет покупателю итог
 * со ссылкой на защищённую платёжную страницу.
 */
add_filter( 'woocommerce_order_actions', function ( $actions, $order ) {
	if ( $order && '1' === $order->get_meta( '_weiss_shipping_quote' ) ) {
		$actions['weiss_send_payment_link'] = 'Отправить покупателю ссылку на оплату';
	}
	return $actions;
}, 10, 2 );

add_action( 'woocommerce_order_action_weiss_send_payment_link', function ( $order ) {
	$email = $order->get_billing_email();

	if ( $order->get_total() <= 0 || $order->get_shipping_total() <= 0 || ! $email ) {
		$order->add_order_note( 'Ссылка на оплату не отправлена: укажите стоимость доставки (итог заказа больше нуля) и e-mail покупателя.' );
		return;
	}

	/* заявка становится обычным неоплаченным заказом: страница оплаты
	   открывается только для «Ожидает оплаты», а не для «На удержании» */
	$order->update_meta_data( '_weiss_shipping_quote', '0' );
	$order->update_meta_data( '_weiss_quote_resolved', current_time( 'mysql' ) );

	/* Стоимость уже известна — строка доставки больше не «расчёт после
	   оформления»: на странице оплаты оставалась пометка заявки (замечание 100).
	   Пометок две: без тарифа и без выбранного региона. */
	foreach ( $order->get_items( 'shipping' ) as $item ) {
		$name = (string) $item->get_name();
		if ( false !== mb_strpos( $name, 'расчёт после оформления' ) || false !== mb_strpos( $name, 'рассчитывается при оформлении' ) ) {
			$item->set_name( 'Курьерская доставка' );
			$item->save();
		}
	}
	$order->update_status( 'pending', 'Стоимость доставки рассчитана: ' . wp_strip_all_tags( wc_price( $order->get_shipping_total() ) ) . '. Покупателю отправляется ссылка на оплату.' );

	$url     = $order->get_checkout_payment_url();
	$subject = 'Заказ № ' . $order->get_order_number() . ' — итог и ссылка на оплату';
	$message = implode( "\n", array(
		'Здравствуйте, ' . $order->get_billing_first_name() . '!',
		'',
		'Мы рассчитали стоимость доставки по вашему заказу № ' . $order->get_order_number() . '.',
		'Итог заказа с доставкой: ' . wp_strip_all_tags( $order->get_formatted_order_total() ) . '.',
		'Оплатить заказ: ' . $url,
		'',
		'Ссылка персональная и действует, пока заказ не оплачен или не отменён.',
		'Если данные не совпадают с ожидаемыми, ответьте на это письмо или позвоните нам.',
	) );

	$sent = wp_mail( $email, $subject, $message );

	$order->add_order_note( $sent
		? 'Покупателю отправлена ссылка на оплату: ' . $email . '.'
		: 'Не удалось отправить ссылку на оплату на ' . $email . '. Ошибка почты зафиксирована в разделе «Письма».' );

	if ( $sent ) {
		$order->update_meta_data( '_weiss_pay_link_sent', current_time( 'mysql' ) );
		$order->save();
	}
} );

/**
 * Заказ со ссылкой на оплату, счётом или заявкой на расчёт не отменяется
 * автоматически через час, как обычный брошенный заказ. WooCommerce отменяет
 * любой «Ожидает оплаты» старше 60 минут, и покупатель, открывший письмо
 * позже, не смог бы оплатить — а по ТЗ 7.5 ссылка действует, пока заказ
 * не оплачен или не отменён менеджером.
 */
add_filter( 'woocommerce_cancel_unpaid_order', function ( $cancel, $order ) {
	if ( ! $order instanceof WC_Order ) {
		return $cancel;
	}

	if ( $order->get_meta( '_weiss_pay_link_sent' )
		|| $order->get_meta( '_weiss_quote_resolved' )
		|| 'bacs' === $order->get_payment_method() ) {
		return false;
	}

	return $cancel;
}, 10, 2 );

/**
 * Срок жизни неоплаченного счёта и заявки — 30 дней, после чего заказ
 * отменяется ежедневной задачей. Без этого фильтр выше оставлял счета и
 * заявки «вечными»: база копила незакрытые заказы (замечание аудита S3).
 * Срок меняется фильтром weiss_stale_order_days.
 */
function weiss_stale_order_days() {
	return max( 1, (int) apply_filters( 'weiss_stale_order_days', 30 ) );
}

/**
 * Отмена просроченных неоплаченных заказов: счета (bacs) и заявки, по
 * которым уже отправлена ссылка на оплату. Заказы с картой не трогаем —
 * там своя логика статусов и подтверждение банка.
 */
function weiss_cancel_stale_orders() {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return 0;
	}

	$days   = weiss_stale_order_days();
	$before = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	$limit  = (int) apply_filters( 'weiss_stale_orders_per_run', 100 );

	/* Отбор по способу оплаты делаем в PHP: под HPOS способ лежит в колонке
	   wc_orders.payment_method, а не в мете, и meta_query по _payment_method
	   там ничего не находит. */
	$orders = wc_get_orders( array(
		'limit'        => $limit,
		'status'       => array( 'pending', 'on-hold' ),
		'type'         => 'shop_order',
		'date_created' => '<' . $before,
		'orderby'      => 'date',
		'order'        => 'ASC',
	) );

	$cancelled = 0;
	foreach ( $orders as $order ) {
		if ( ! $order instanceof WC_Order || $order->is_paid() ) {
			continue;
		}

		$method = (string) $order->get_payment_method();
		if ( ! in_array( $method, array( 'bacs', 'weiss_quote' ), true )
			&& ! $order->get_meta( '_weiss_pay_link_sent' ) ) {
			continue;
		}

		$order->update_status(
			'cancelled',
			sprintf( 'Заказ отменён автоматически: не оплачен %d дн. после оформления. Если оплата придёт, заказ нужно восстановить вручную.', $days )
		);
		$cancelled++;
	}

	return $cancelled;
}

add_action( 'weiss_cleanup_stale_orders', 'weiss_cancel_stale_orders' );

/** Задача ставится при активации темы и восстанавливается, если пропала. */
function weiss_schedule_cleanup() {
	if ( ! wp_next_scheduled( 'weiss_cleanup_stale_orders' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'weiss_cleanup_stale_orders' );
	}
}
add_action( 'after_switch_theme', 'weiss_schedule_cleanup' );
add_action( 'init', 'weiss_schedule_cleanup', 20 );

add_action( 'switch_theme', function () {
	wp_clear_scheduled_hook( 'weiss_cleanup_stale_orders' );
} );

/**
 * Колонка «Доставка» в списке заказов: менеджер сразу видит заявки на
 * расчёт и регион с точной стоимостью (ТЗ 7.4–7.5).
 */
function weiss_orders_delivery_column( $order ) {
	if ( '1' === $order->get_meta( '_weiss_shipping_quote' ) ) {
		echo '<span style="color:#d0433a">Заявка на расчёт</span>';
		return;
	}

	$region = (string) $order->get_meta( '_weiss_delivery_region' );
	$cost   = (float) $order->get_shipping_total();

	echo esc_html( $region ? $region : '—' );
	if ( $cost > 0 ) {
		echo '<br><small>' . wp_kses_post( wc_price( $cost ) ) . '</small>';
	}
}

add_filter( 'woocommerce_shop_order_list_table_columns', function ( $columns ) {
	$columns['weiss_delivery'] = 'Доставка';
	return $columns;
} );
add_action( 'woocommerce_shop_order_list_table_custom_column', function ( $column, $order ) {
	if ( 'weiss_delivery' === $column ) {
		weiss_orders_delivery_column( $order );
	}
}, 10, 2 );

/* запасной путь для установок без HPOS */
add_filter( 'manage_edit-shop_order_columns', function ( $columns ) {
	$columns['weiss_delivery'] = 'Доставка';
	return $columns;
} );
add_action( 'manage_shop_order_posts_custom_column', function ( $column, $post_id ) {
	if ( 'weiss_delivery' === $column ) {
		$order = wc_get_order( $post_id );
		if ( $order ) {
			weiss_orders_delivery_column( $order );
		}
	}
}, 10, 2 );

/** Таблица тарифов: «WooCommerce → Тарифы доставки». */
add_action( 'admin_menu', function () {
	add_submenu_page(
		'woocommerce',
		'Тарифы доставки',
		'Тарифы доставки',
		'manage_woocommerce',
		'weiss-delivery',
		'weiss_delivery_admin_page'
	);
} );

function weiss_delivery_admin_page() {
	$raw = (string) get_option( 'weiss_delivery_tariffs', '' );
	if ( '' === trim( $raw ) ) {
		$raw = weiss_delivery_tariffs_default();
	}
	$pickup_address = (string) get_option( 'weiss_pickup_address', '' );
	$pickup_hours   = (string) get_option( 'weiss_pickup_hours', '' );

	/* Черновик неудачного сохранения: раньше при ошибке введённый текст
	   пропадал и таблицу приходилось набирать заново (замечание 101). */
	$draft = get_transient( 'weiss_delivery_errors_' . get_current_user_id() );
	if ( is_array( $draft ) && isset( $draft['errors'] ) ) {
		delete_transient( 'weiss_delivery_errors_' . get_current_user_id() );
		$errors         = (array) $draft['errors'];
		$raw            = (string) ( $draft['raw'] ?? $raw );
		$pickup_address = (string) ( $draft['pickup_address'] ?? $pickup_address );
		$pickup_hours   = (string) ( $draft['pickup_hours'] ?? $pickup_hours );
	} else {
		$errors = $draft;
		if ( $errors ) {
			delete_transient( 'weiss_delivery_errors_' . get_current_user_id() );
		}
	}
	?>
	<div class="wrap">
		<h1>Тарифы доставки</h1>
		<?php if ( isset( $_GET['updated'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p>Условия доставки сохранены.</p></div>
		<?php endif; ?>
		<?php if ( $errors ) : ?>
			<div class="notice notice-error"><p>Тарифы не сохранены. Исправьте строки:</p>
				<ul><?php foreach ( (array) $errors as $weiss_error ) : ?><li><?php echo esc_html( $weiss_error ); ?></li><?php endforeach; ?></ul>
			</div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="weiss_delivery_save">
			<?php wp_nonce_field( 'weiss_delivery_save' ); ?>
			<h2>Самовывоз</h2>
			<p>Адрес и часы показываются покупателю в оформлении заказа при выбранном самовывозе и в письме о заказе (ТЗ 7.6). Данные берутся из утверждённой таблицы Заказчика.</p>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="weiss-pickup-address">Адрес точки</label></th>
					<td><input class="regular-text" type="text" id="weiss-pickup-address" name="weiss_pickup_address"
						value="<?php echo esc_attr( $pickup_address ); ?>"
						placeholder="Например, Москва, ул. Лесная, д. 10"></td>
				</tr>
				<tr>
					<th><label for="weiss-pickup-hours">Часы работы</label></th>
					<td><input class="regular-text" type="text" id="weiss-pickup-hours" name="weiss_pickup_hours"
						value="<?php echo esc_attr( $pickup_hours ); ?>"
						placeholder="Например, пн–пт 10:00–19:00, сб 10:00–16:00">
					<p class="description">Пока поля пустые, в оформлении выводится только «Самовывоз» и стоимость.</p></td>
				</tr>
			</table>
			<h2>Регионы и тарифы</h2>
			<p>По одной строке на регион: <code>Регион | Стоимость, ₽ | Срок | Бесплатно от, ₽</code>. Список регионов на оформлении заказа строится из этой таблицы.</p>
			<p>Четвёртое поле — порог бесплатной доставки: он сравнивается с суммой товаров после скидки. Пустое поле — бесплатной доставки в регионе нет.</p>
			<p>Пустая стоимость — регион без тарифа: заказ оформляется как заявка на расчёт, деньги не списываются, менеджер присылает итог и ссылку на оплату.</p>
			<textarea name="weiss_delivery_tariffs" rows="10" class="large-text code"><?php echo esc_textarea( $raw ); ?></textarea>
			<?php submit_button( 'Сохранить тарифы' ); ?>
		</form>
	</div>
	<?php
}

add_action( 'admin_init', function () {
	/* Опция только читается темой: форма сохраняется своим обработчиком
	   admin_post_weiss_delivery_save, options.php не участвует. Поэтому
	   register_setting здесь не нужен (замечание аудита S4) — остаётся
	   регистрация значения по умолчанию для get_option(). */
	if ( false === get_option( 'weiss_delivery_tariffs', false ) ) {
		add_option( 'weiss_delivery_tariffs', weiss_delivery_tariffs_default() );
	}
} );

/**
 * Тарифы правит менеджер: у него есть manage_woocommerce, а options.php
 * требует manage_options и отклонял сохранение. Поэтому своя обработка.
 */
add_action( 'admin_post_weiss_delivery_save', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'Недостаточно прав для изменения тарифов.' );
	}

	check_admin_referer( 'weiss_delivery_save' );

	$raw    = sanitize_textarea_field( wp_unslash( $_POST['weiss_delivery_tariffs'] ?? '' ) );
	$errors = weiss_delivery_tariffs_errors( $raw );
	$pickup_address = sanitize_text_field( wp_unslash( $_POST['weiss_pickup_address'] ?? '' ) );
	$pickup_hours   = sanitize_text_field( wp_unslash( $_POST['weiss_pickup_hours'] ?? '' ) );

	if ( $errors ) {
		set_transient( 'weiss_delivery_errors_' . get_current_user_id(), array(
			'errors'         => $errors,
			'raw'            => $raw,
			'pickup_address' => $pickup_address,
			'pickup_hours'   => $pickup_hours,
		), 60 );
		wp_safe_redirect( add_query_arg( array( 'page' => 'weiss-delivery' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	update_option( 'weiss_delivery_tariffs', $raw );
	update_option( 'weiss_pickup_address', $pickup_address );
	update_option( 'weiss_pickup_hours', $pickup_hours );

	wp_safe_redirect( add_query_arg( array(
		'page'    => 'weiss-delivery',
		'updated' => '1',
	), admin_url( 'admin.php' ) ) );
	exit;
} );
