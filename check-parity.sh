#!/bin/sh
# Сверка двух копий вёрстки: тема WordPress и статический прототип.
#
# Источник истины — тема (03_wp/.../themes/weiss-color). Прототип
# (02_верстка) нужен для показа заказчику и для быстрых правок без WP.
#
#   CSS  — должны совпадать побайтово (с точностью до перевода строк).
#   JS   — расходятся осознанно: в теме скрипты знают про WooCommerce
#          (AJAX оформления, локализованные переменные, корзина), в
#          прототипе этих данных нет. Расхождения по JS печатаются
#          справочно и не считаются ошибкой.
#
# Запуск из корня репозитория:  sh check-parity.sh

THEME="03_wp/wp-content/themes/weiss-color"
PROTO="02_верстка"
fail=0

# base.bundle.css — производный файл для WordPress (python build-css.py),
# в прототипе его нет: там страницы подключают те же CSS по отдельности.
SKIP="base.bundle.css"

printf '%s\n' "— CSS —"
for f in "$THEME"/css/*.css; do
	name=$(basename "$f")
	[ "$name" = "$SKIP" ] && continue
	src="$PROTO/css/$name"
	if [ ! -f "$src" ]; then
		printf '  только в теме:      %s\n' "$name"
		continue
	fi
	if ! diff -q --strip-trailing-cr "$src" "$f" >/dev/null 2>&1; then
		printf '  РАСХОДЯТСЯ:         %s\n' "$name"
		fail=$((fail + 1))
	fi
done

printf '%s\n' "— JS (справочно, расхождение ожидаемо) —"
for f in "$THEME"/js/*.js; do
	name=$(basename "$f")
	src="$PROTO/js/$name"
	if [ ! -f "$src" ]; then
		printf '  только в теме:      %s\n' "$name"
		continue
	fi
	if ! diff -q --strip-trailing-cr "$src" "$f" >/dev/null 2>&1; then
		printf '  расходятся:         %s\n' "$name"
	fi
done

printf '%s\n' "— файлы только в прототипе —"
for f in "$PROTO"/css/*.css "$PROTO"/js/*.js; do
	name=$(basename "$f")
	dir=$(basename "$(dirname "$f")")
	[ -f "$THEME/$dir/$name" ] || printf '  %s/%s\n' "$dir" "$name"
done

printf '%s\n' "— сборка css/base.bundle.css —"
BUNDLE="$THEME/css/base.bundle.css"
if [ ! -f "$BUNDLE" ]; then
	printf '  нет бандла:          запустите python build-css.py\n'
else
	BUNDLE_MT=$(stat -c %Y "$BUNDLE" 2>/dev/null || echo 0)
	NEWEST=0
	for n in reset variables base layout components responsive modals; do
		MT=$(stat -c %Y "$THEME/css/$n.css" 2>/dev/null || echo 0)
		[ "$MT" -gt "$NEWEST" ] && NEWEST=$MT
	done
	if [ "$BUNDLE_MT" -lt "$NEWEST" ]; then
		printf '  УСТАРЕЛ:             бандл старше исходников, тема грузит отдельные файлы\n'
		fail=$((fail + 1))
	else
		printf '  свежий\n'
	fi
fi

if [ "$fail" -gt 0 ]; then
	printf '\nCSS расходится в %s файлах. Перенесите из темы в прототип:\n' "$fail"
	printf '  for f in %s/css/*.css; do cp "$f" %s/css/; done\n' "$THEME" "$PROTO"
	exit 1
fi

printf '\nCSS совпадает.\n'
