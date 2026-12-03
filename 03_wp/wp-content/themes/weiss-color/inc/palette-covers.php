<?php
/**
 * Обложки палитр (ТЗ 5.1): загрузка из админки и вывод в карточке.
 *
 * Обложка хранится в опции weiss_palette_covers: имя палитры => ID вложения.
 * Если обложки нет, карточка показывает мозаику из первых шести цветов —
 * поэтому палитру можно добавлять в реестр, не дожидаясь картинки.
 */

/** Карта обложек: имя палитры => ID вложения. */
function weiss_palette_covers() {
	$covers = get_option( 'weiss_palette_covers', array() );
	return is_array( $covers ) ? $covers : array();
}

/**
 * Обложка палитры: url, width, height, alt — или null, если не задана.
 * Размер отдаём исходный: файл готовится под слот 437×335 в двойном масштабе.
 */
function weiss_palette_cover( $palette ) {
	$covers = weiss_palette_covers();
	$id     = isset( $covers[ $palette ] ) ? (int) $covers[ $palette ] : 0;
	if ( $id <= 0 ) {
		return null;
	}

	$src = wp_get_attachment_image_src( $id, 'full' );
	if ( ! $src ) {
		return null;
	}

	$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );

	return array(
		'url'    => $src[0],
		'width'  => (int) $src[1],
		'height' => (int) $src[2],
		'alt'    => $alt ? $alt : 'Веер палитры ' . $palette,
	);
}

/** Медиатека нужна только на странице «Колеровка». */
function weiss_palette_covers_admin_assets( $hook ) {
	if ( 'woocommerce_page_weiss-colors' === $hook ) {
		wp_enqueue_media();
	}
}
add_action( 'admin_enqueue_scripts', 'weiss_palette_covers_admin_assets' );

/** Блок «Обложки палитр» внизу страницы «Колеровка». */
function weiss_palette_covers_section() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$palettes = weiss_color_palettes_active();
	$covers   = weiss_palette_covers();
	$notice   = '';

	if ( isset( $_POST['weiss_covers_submit'] ) && check_admin_referer( 'weiss_palette_covers' ) ) {
		$incoming = isset( $_POST['weiss_cover'] ) && is_array( $_POST['weiss_cover'] ) ? wp_unslash( $_POST['weiss_cover'] ) : array();
		$saved    = array();
		foreach ( $incoming as $palette => $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$saved[ sanitize_text_field( $palette ) ] = $id;
			}
		}
		update_option( 'weiss_palette_covers', $saved, false );
		$covers = $saved;
		$notice = sprintf( 'Обложки сохранены: %d из %d палитр.', count( $saved ), count( $palettes ) );
	}
	?>
	<hr style="margin:32px 0 24px">
	<h2>Обложки палитр</h2>
	<p class="description" style="max-width:760px">
		Пропорция карточки на сайте — 437:335 (примерно 4:3). Файл — JPG или PNG на светлом фоне,
		желательно 874×670 px. Если обложки нет, на карточке показывается мозаика из первых шести цветов палитры.
	</p>

	<?php if ( $notice ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
	<?php endif; ?>

	<form method="post">
		<?php wp_nonce_field( 'weiss_palette_covers' ); ?>
		<table class="widefat striped" style="max-width:900px">
			<thead>
				<tr>
					<th style="width:110px">Обложка</th>
					<th>Палитра</th>
					<th style="width:230px">Действие</th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $palettes as $palette ) : ?>
				<?php
				$name  = $palette->palette;
				$id    = isset( $covers[ $name ] ) ? (int) $covers[ $name ] : 0;
				$thumb = $id ? wp_get_attachment_image( $id, array( 96, 74 ), false, array( 'style' => 'width:96px;height:auto;display:block' ) ) : '';
				?>
				<tr class="weiss-cover-row">
					<td>
						<?php echo $thumb; // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<span class="weiss-cover-empty"<?php echo $thumb ? ' style="display:none"' : ''; ?>>мозаика</span>
					</td>
					<td>
						<strong><?php echo esc_html( $name ); ?></strong><br>
						<small><?php echo (int) $palette->total; ?> цветов</small>
					</td>
					<td>
						<input type="hidden" name="weiss_cover[<?php echo esc_attr( $name ); ?>]" value="<?php echo $id ? (int) $id : ''; ?>">
						<button type="button" class="button weiss-cover-pick">Выбрать</button>
						<button type="button" class="button-link weiss-cover-clear" style="margin-left:8px">Убрать</button>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p><button type="submit" name="weiss_covers_submit" value="1" class="button button-primary">Сохранить обложки</button></p>
	</form>

	<script>
	jQuery( function ( $ ) {
		$( '.weiss-cover-pick' ).on( 'click', function ( e ) {
			e.preventDefault();
			var row = $( this ).closest( '.weiss-cover-row' );
			var frame = wp.media( {
				title: 'Обложка палитры',
				button: { text: 'Использовать' },
				library: { type: 'image' },
				multiple: false
			} );
			frame.on( 'select', function () {
				var att = frame.state().get( 'selection' ).first().toJSON();
				var url = att.sizes && att.sizes.thumbnail ? att.sizes.thumbnail.url : att.url;
				row.find( 'input[type=hidden]' ).val( att.id );
				var img = row.find( 'img' );
				if ( img.length ) {
					img.attr( 'src', url ).show();
				} else {
					row.find( 'td:first' ).prepend( $( '<img style="width:96px;height:auto;display:block">' ).attr( 'src', url ) );
				}
				row.find( '.weiss-cover-empty' ).hide();
			} );
			frame.open();
		} );

		$( '.weiss-cover-clear' ).on( 'click', function ( e ) {
			e.preventDefault();
			var row = $( this ).closest( '.weiss-cover-row' );
			row.find( 'input[type=hidden]' ).val( '' );
			row.find( 'img' ).hide();
			row.find( '.weiss-cover-empty' ).show();
		} );
	} );
	</script>
	<?php
}
