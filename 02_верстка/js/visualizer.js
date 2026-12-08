// visualizer.js — визуализатор (раздел 6): переключение сцен интерьера
// (гостиная / кухня / ванная / детская), выбор оттенка и постраничный
// список оттенков каталога ACE PAINT.
//
// Перекраска стен: слой цвета по маске сцены + mix-blend-mode: multiply.

(() => {
  const root = document.querySelector('.viz-page');
  if (!root) return;

  /* ---------- Элементы ---------- */
  const grid = root.querySelector('.viz-swatches');
  const pager = root.querySelector('.viz-pagination');
  const hero = root.querySelector('.viz-hero');
  const heroImg = root.querySelector('.viz-hero__img');
  const paint = root.querySelector('.viz-hero__paint');
  const thumbs = Array.from(root.querySelectorAll('.viz-thumb'));
  const nextBtn = root.querySelector('.viz-next');
  const prevBtn = root.querySelector('.viz-prev');

  /* ---------- Данные ---------- */
  const COLORS = Array.isArray(window.ACE_COLORS) ? window.ACE_COLORS : [];
  const PER_PAGE = 18;
  const TOTAL_PAGES = Math.max(1, Math.ceil(COLORS.length / PER_PAGE));

  // Средняя яркость белой стены сцены: компенсирует затемнение от multiply,
  // чтобы итоговый тон стены совпадал со свотчем.
  const WALL_RGB = {
    living: [253, 253, 253],
    bath: [250, 250, 250],
    kitchen: [250, 250, 250],
    kids: [251, 251, 251],
  };

  let page = 0;
  let scene = Math.max(0, thumbs.findIndex((t) => t.classList.contains('viz-thumb--active')));
  let wall = WALL_RGB[thumbs[scene]?.dataset.scene] || [255, 255, 255];
  let currentHex = null;

  // Маски грузим заранее: иначе при смене сцены слой краски на миг
  // показывается без маски — весь кадр, включая мебель.
  const maskPreloads = [];
  /* Фотографии сцен по 0,5–1 МБ: качаем заранее, но после текущего кадра,
     чтобы переключение не ждало загрузку. */
  const scenePreloads = new Map();
  function preloadScenes() {
    thumbs.forEach((thumb) => {
      const src = thumb.dataset.img;
      if (!src || scenePreloads.has(src)) return;
      const img = new Image();
      img.decoding = 'async';
      img.src = src;
      scenePreloads.set(src, img);
    });
  }
  function whenIdle(fn) {
    if ('requestIdleCallback' in window) requestIdleCallback(fn, { timeout: 2000 });
    else setTimeout(fn, 300);
  }
  thumbs.forEach((thumb) => {
    if (!thumb.dataset.mask) return;
    const img = new Image();
    img.src = thumb.dataset.mask;
    maskPreloads.push(img);
  });
  /* Слой краски показываем только когда сама фотография отрисована:
     иначе на белом фоне видна одна маска — «контур» вместо интерьера. */
  if (hero && heroImg) {
    if (heroImg.complete && heroImg.naturalWidth) {
      hero.classList.add('viz-hero--ready');
      whenIdle(preloadScenes);
    } else {
      heroImg.addEventListener('load', () => {
        hero.classList.add('viz-hero--ready');
        whenIdle(preloadScenes);
      }, { once: true });
    }
  }

  /* ---------- Перекраска стен ---------- */
  function hexToRgb(hex) {
    const value = String(hex || '').replace('#', '');
    if (value.length !== 6) return null;
    const num = parseInt(value, 16);
    return [(num >> 16) & 255, (num >> 8) & 255, num & 255];
  }

  function applyColor(hex) {
    if (!hex || !paint) return;
    currentHex = hex;
    const rgb = hexToRgb(hex);
    if (!rgb) return;

    // layer = target * 255 / wall — multiply на фото даёт ровно target
    const layer = rgb.map((channel, i) =>
      Math.min(255, Math.round((channel * 255) / wall[i]))
    );
    paint.style.backgroundColor = 'rgb(' + layer.join(', ') + ')';
  }

  /* ---------- Список оттенков ---------- */
  function selectSwatch(button) {
    if (!button) return;
    grid.querySelectorAll('.viz-swatch').forEach((item) => {
      const active = item === button;
      item.classList.toggle('viz-swatch--active', active);
      item.setAttribute('aria-pressed', String(active));
    });
    applyColor(button.dataset.hex);
  }

  function renderSwatches() {
    if (!grid || !COLORS.length) return;

    const start = page * PER_PAGE;
    const slice = COLORS.slice(start, start + PER_PAGE);

    grid.innerHTML = '';
    slice.forEach((color) => {
      const li = document.createElement('li');
      const button = document.createElement('button');
      button.className = 'viz-swatch';
      button.type = 'button';
      button.dataset.hex = color.hex;
      button.setAttribute('aria-pressed', 'false');
      button.setAttribute('aria-label', 'Оттенок ' + color.code);
      /* Плитка собирается узлами, а не строкой: код оттенка приходит из
         реестра цветов (файл от заказчика) и до этой правки попадал в
         innerHTML как разметка — то есть любой HTML в поле code исполнялся
         у всех посетителей визуализатора. */
      const fill = document.createElement('span');
      fill.className = 'viz-swatch__fill';
      fill.style.background = color.hex;
      const label = document.createElement('span');
      label.className = 'viz-swatch__label';
      label.textContent = color.code;
      button.appendChild(fill);
      button.appendChild(label);
      li.appendChild(button);
      grid.appendChild(li);
    });

    // на каждой странице сразу подсвечиваем первый оттенок
    selectSwatch(grid.querySelector('.viz-swatch'));
  }

  grid?.addEventListener('click', (event) => {
    const button = event.target.closest('.viz-swatch');
    if (button) selectSwatch(button);
  });

  /* ---------- Пагинация оттенков ---------- */
  function renderPager() {
    if (!pager) return;

    pager.querySelectorAll('.pagination__item').forEach((item) => {
      const label = item.textContent.trim();

      if (/^\d+$/.test(label)) {
        const index = Number(label) - 1;
        if (index === page) item.setAttribute('aria-current', 'page');
        else item.removeAttribute('aria-current');
        return;
      }

      const isPrev = /назад/i.test(label);
      const disabled = isPrev ? page === 0 : page >= TOTAL_PAGES - 1;
      item.setAttribute('aria-disabled', String(disabled));
    });
  }

  function goToPage(next) {
    const target = Math.min(Math.max(next, 0), TOTAL_PAGES - 1);
    if (target === page) return;
    page = target;
    renderSwatches();
    renderPager();
  }

  pager?.addEventListener('click', (event) => {
    const item = event.target.closest('.pagination__item');
    if (!item) return;
    event.preventDefault();

    const label = item.textContent.trim();
    if (/^\d+$/.test(label)) goToPage(Number(label) - 1);
    else if (/назад/i.test(label)) goToPage(page - 1);
    else goToPage(page + 1);
  });

  /* ---------- Сцены интерьера ---------- */
  function renderThumbs() {
    thumbs.forEach((thumb, index) => {
      const active = index === scene;
      thumb.classList.toggle('viz-thumb--active', active);
      if (active) thumb.setAttribute('aria-current', 'true');
      else thumb.removeAttribute('aria-current');
    });
  }

  function showScene(thumb) {
    const src = thumb.dataset.img;
    const alt = thumb.dataset.alt;
    const mask = thumb.dataset.mask;

    if (src && heroImg.getAttribute('src') !== src) heroImg.src = src;
    if (alt) heroImg.alt = alt;
    if (mask && hero) hero.style.setProperty('--viz-mask', 'url("' + mask + '")');

    wall = WALL_RGB[thumb.dataset.scene] || [255, 255, 255];
    applyColor(currentHex);
  }

  function setScene(index) {
    if (!thumbs.length) return;
    // без прокрутки по кругу: на краях соответствующая стрелка скрыта
    scene = Math.min(Math.max(index, 0), thumbs.length - 1);
    renderThumbs();

    if (prevBtn) prevBtn.hidden = scene === 0;
    if (nextBtn) nextBtn.hidden = scene === thumbs.length - 1;

    const thumb = thumbs[scene];
    const src = thumb.dataset.img;
    if (!src || heroImg.getAttribute('src') === src) {
      showScene(thumb);
      return;
    }

    /* Фотографию меняем только после декодирования: пока кадр качается,
       на белом фоне остаётся один слой краски — «контур» вместо мебели. */
    let pre = scenePreloads.get(src);
    if (!pre) {
      pre = new Image();
      pre.decoding = 'async';
      pre.src = src;
      scenePreloads.set(src, pre);
    }
    const show = () => {
      if (thumbs[scene] === thumb) showScene(thumb);
    };
    if (pre.decode) pre.decode().then(show, show);
    else if (pre.complete && pre.naturalWidth) show();
    else pre.addEventListener('load', show, { once: true });
  }

  thumbs.forEach((thumb, index) => {
    thumb.addEventListener('click', () => setScene(index));
  });

  nextBtn?.addEventListener('click', () => setScene(scene + 1));
  prevBtn?.addEventListener('click', () => setScene(scene - 1));

  /* ---------- Старт ---------- */
  setScene(scene);
  renderSwatches();
  renderPager();
})();
