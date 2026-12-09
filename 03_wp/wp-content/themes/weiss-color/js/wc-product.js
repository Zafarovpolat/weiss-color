// wc-product.js — выбор фасовки на карточке товара.
//
// Кнопки разбиты по строкам: одна строка на атрибут (объём, покрытие).
// Данные вариантов приходят отдельным JSON (script[data-weiss-variants]),
// поэтому подпись кнопки — только значение своего атрибута, как в макете:
// раньше объём и покрытие склеивались в одну подпись «0,8 л / Глянцевый»,
// и кнопка выходила вдвое шире макетной (замечание клиента 09.12.2026).
(() => {
  'use strict';

  const volumes = document.querySelector('[data-weiss-volumes]');
  if (!volumes) return;

  const dataEl = document.querySelector('[data-weiss-variants]');
  let variants = [];
  if (dataEl) {
    try {
      variants = JSON.parse(dataEl.textContent) || [];
    } catch (error) {
      variants = [];
    }
  }
  if (!variants.length) return;

  const buttons = Array.from(volumes.querySelectorAll('.p-volumes__item'));
  const priceEl = document.querySelector('[data-weiss-price]');
  const noteEl = document.querySelector('[data-weiss-price-note]');
  const boxEl = document.querySelector('[data-weiss-tint]');
  const addBtn = document.querySelector('.p-price__btn[data-weiss-add]');
  const vizLink = document.querySelector('[data-weiss-viz-base]');

  /* Копейки — только когда они есть (как weiss_price_compact): доплата
     за колеровку бывает дробной, округление до рубля расходилось с корзиной. */
  const format = (value) => {
    const number = Number(value);
    const decimals = Math.abs(number - Math.round(number)) > 0.004 ? 2 : 0;
    return number.toFixed(decimals)
      .replace('.', ',')
      .replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0') + '₽';
  };

  const tinted = boxEl && boxEl.getAttribute('data-weiss-tint') === '1';

  const note = (state) => {
    if (!noteEl) return;
    if (!tinted) {
      noteEl.textContent = 'Цена указана за базовый вариант, итоговая стоимость рассчитывается при выбранном объёме';
    } else if (state === 'off') {
      noteEl.textContent = 'Колеровка для этой фасовки не предусмотрена. Выберите другой объём или базовый цвет без колеровки.';
    } else if (state === 'unknown') {
      noteEl.textContent = 'Стоимость колеровки для этого объёма ещё не согласована — оформить заказ с колеровкой нельзя. Выберите другой объём или купите базовый цвет без колеровки.';
    } else {
      noteEl.textContent = 'Цена указана за выбранный объём с доплатой за колеровку.';
    }
  };

  const skuEl = document.querySelector('[data-weiss-sku] span');
  const skuBox = document.querySelector('[data-weiss-sku]');
  const stockEl = document.querySelector('[data-weiss-stock] span');
  const noticeEl = document.querySelector('[data-weiss-variation-notice]');
  const heroImg = document.querySelector('.p-hero__can img');

  /* Выбранные значения по атрибутам: { 'attribute_pa_obem': '0-8-l', … } */
  const selected = Object.assign({}, variants[0].attrs);

  const apply = (variant) => {
    const base = Number(variant.price);
    const surcharge = variant.surcharge;
    const known = surcharge !== null && surcharge !== undefined;
    const tinting = variant.tinting !== false;
    const inStock = variant.stock !== false;
    const sku = variant.sku || '';
    const image = variant.image;

    if (priceEl) {
      priceEl.textContent = format(tinted && tinting && known ? base + Number(surcharge) : base);
    }
    note(tinted ? (tinting ? (known ? 'known' : 'unknown') : 'off') : '');

    if (skuBox && skuEl) {
      skuEl.textContent = sku;
      skuBox.hidden = !sku;
    }
    if (stockEl) stockEl.textContent = inStock ? 'В наличии' : 'Нет в наличии';
    /* wp_get_attachment_image() отдаёт srcset, а он приоритетнее src:
       без сброса браузер продолжает показывать прежнюю банку. */
    if (heroImg && image) {
      heroImg.removeAttribute('srcset');
      heroImg.removeAttribute('sizes');
      heroImg.src = image;
      /* Ширина героя выводится из пропорций фото, а они у каждой фасовки
         свои. Обновляем атрибуты после загрузки, иначе браузер до неё
         закладывает ширину прежней банки. */
      if (heroImg.decode) {
        heroImg.decode().then(() => {
          heroImg.width = Math.round(heroImg.naturalWidth / 2);
          heroImg.height = Math.round(heroImg.naturalHeight / 2);
        }).catch(() => {});
      }
    }

    /* Товар не в наличии не продаётся (ТЗ 4.4): кнопка не должна выглядеть рабочей */
    if (addBtn) {
      addBtn.disabled = !inStock;
      addBtn.textContent = inStock ? 'В корзину' : 'Нет в наличии';
      addBtn.setAttribute('data-weiss-variation', variant.id);
      addBtn.setAttribute('data-weiss-attributes', JSON.stringify(variant.attrs));
    }

    if (noticeEl) {
      const problem = !inStock
        ? 'Этой фасовки нет в наличии. Выберите другой объём.'
        : (tinted && !tinting ? 'Колеровка для этой фасовки не предусмотрена. Выберите другой объём.' : '');
      noticeEl.textContent = problem;
      noticeEl.hidden = !problem;
    }

    if (vizLink) {
      const url = new URL(vizLink.getAttribute('data-weiss-viz-base'), window.location.href);
      url.searchParams.set('weiss_variation', variant.id);
      vizLink.href = url.toString();
    }
  };

  /* Нажатое состояние: кнопка активна, если её значение выбрано. */
  const syncButtons = () => {
    buttons.forEach((button) => {
      const attr = button.getAttribute('data-attr');
      const value = button.getAttribute('data-value');
      button.setAttribute('aria-pressed', String(selected[attr] === value));
    });
  };

  /* Вариант по выбранным значениям. Если сочетания нет (например, у товара
     не бывает «10 л + глянцевый»), берём ближайший с только что нажатым
     значением и подтягиваем остальные атрибуты из него. */
  const pick = (attr) => {
    const pool = variants.filter((variant) => variant.attrs[attr] === selected[attr]);
    const exact = pool.find((variant) => Object.keys(selected).every(
      (key) => !selected[key] || variant.attrs[key] === selected[key]
    ));
    const chosen = exact || pool[0];
    if (!chosen) return null;

    Object.keys(chosen.attrs).forEach((key) => {
      selected[key] = chosen.attrs[key];
    });
    return chosen;
  };

  volumes.addEventListener('click', (event) => {
    const button = event.target.closest('.p-volumes__item');
    if (!button || !volumes.contains(button)) return;

    const attr = button.getAttribute('data-attr');
    if (!attr) return;

    selected[attr] = button.getAttribute('data-value');

    const variant = pick(attr);
    if (!variant) return;

    apply(variant);
    syncButtons();
  });

  /* Первое состояние — как отрисовал сервер: цена, картинка и артикул уже
     первого варианта, здесь только синхронизируем нажатые кнопки, чтобы
     разметка и JS не расходились. */
  syncButtons();
})();
