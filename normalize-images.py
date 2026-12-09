#!/usr/bin/env python3
"""Готовит два набора картинок товара из присланных исходников.

Зачем два набора (замечание клиента 09.12.2026, вторая итерация):

  * Превью каталога живёт в жёстком кадре 137×200 (2x — 274×400). В макете
    банка занимает этот кадр почти целиком (135×190 при кадре 135×197),
    поэтому превью должно быть обрезано вплотную к банке и выровнено по
    общему низу — иначе сетка выглядит «разной тарой».
  * Картинка внутренней страницы живёт в блоке 326×480 и должна быть
    крупной: в макете банка 308×486, то есть почти во всю ширину блока.
    Здесь же сохраняется разница по объёму: 0,5 л заметно меньше 3 л.

Один общий холст с большими полями не годится: в превью он даёт мелкую
банку, а на странице товара — маленькую картинку в большом блоке.

Запуск из корня репозитория:
    python normalize-images.py <папка-исходников> <папка-результат>

На выходе для каждого исходника NAME.png:
    NAME-card.png     137×200   (1x для превью)
    NAME-card-2x.png  274×400   (2x для превью)
    NAME-hero.webp    652×960   (страница товара, 2x от 326×480)

Карта «файл → объём» лежит в image-volumes.json (снята с сайта).
"""

import json
import math
import os
import sys

from PIL import Image

# Превью: пропорция ровно 137:200.
CARD_W, CARD_H = 137, 200
CARD_SCALE = 2

# Внутренняя страница: пропорция блока в разметке — 326:480, файл в 2x.
HERO_W, HERO_H = 652, 960
# WebP: на странице товара PNG весил ~460 КБ, WebP q90 — ~40 КБ
# без видимой разницы на мелком тексте этикетки.
HERO_QUALITY = 90

# Доля кадра, которую занимает банка в превью. В макете — 0.96 по ширине.
CARD_FILL = 0.95
CARD_BASELINE = 0.975

# Заполнение кадра на странице товара.
#
# Кадр героя портретный (326:480), а банки на фото разной формы: 0,5 л —
# широкая и низкая (пропорция 0,86–0,90), 0,8 л — высокая и узкая (0,65–0,72),
# 3 л и вёдра — приземистые (0,95–1,23). Поэтому размер считается по площади
# внутри одного товара: самая большая фасовка занимает максимум, который
# пускает кадр, остальные — долю от неё (0,86…1,0). Иначе 3 л выходила
# меньше 0,5 л — ровно то, на что указал клиент.
HERO_STEP = 0.82
# Банки с разницей пропорций больше этого считаем разными предметами
# (канистра ~0,68 против ведра ~1,2) и в один порядок не ставим.
ASPECT_TOL = 0.15
HERO_MAX_W = 0.96
HERO_MAX_H = 0.97
HERO_BASELINE = 0.975

# Ширина блока картинки в разметке — для печати размеров «как на экране».
HERO_DISPLAY_W = 321

ALPHA_MIN = 24


def cut_out(src_path):
    """Обрезает прозрачные поля; возвращает (картинка, ошибка)."""
    image = Image.open(src_path).convert("RGBA")
    alpha = image.split()[3].point(lambda a: 255 if a > ALPHA_MIN else 0)
    bbox = alpha.getbbox()
    if not bbox:
        return None, "пустая картинка"
    jar = image.crop(bbox)
    if not jar.width or not jar.height:
        return None, "нулевой размер"
    return jar, None


def place(jar, canvas_size, width, height, baseline):
    """Ставит банку по центру холста, низ — на базовой линии."""
    canvas = Image.new("RGBA", canvas_size, (0, 0, 0, 0))
    resized = jar.resize((max(1, round(width)), max(1, round(height))), Image.LANCZOS)
    x = (canvas_size[0] - resized.width) // 2
    y = round(baseline * canvas_size[1]) - resized.height
    canvas.paste(resized, (x, max(0, y)), resized)
    return canvas


def make_card(jar, scale=1):
    """Превью: банка вписана в кадр по большей стороне."""
    w, h = CARD_W * scale, CARD_H * scale
    aspect = jar.width / jar.height
    fit_w, fit_h = CARD_FILL * w, CARD_FILL * h
    if fit_w / fit_h > aspect:
        height = fit_h
        width = height * aspect
    else:
        width = fit_w
        height = width / aspect
    return place(jar, (w, h), width, height, CARD_BASELINE)


def hero_plan(entries):
    """Размеры банок на странице товара для одного товара.

    Подгонка «по кадру» не годится: у одного товара банки на фото разной
    формы (0,5 л — широкая и низкая, 0,8 л — высокая и узкая, 3 л —
    приземистая). При одинаковом заполнении кадра 3 л выходила МЕНЬШЕ
    0,5 л по площади — это и было замечанием «3 л меньше, чем 0,5 л».

    Выравниваем порядок только между банками похожей формы (разница
    пропорций до ASPECT_TOL): идём от старшей фасовки вниз, каждая
    следующая — не больше HERO_STEP от предыдущей. Канистра и ведро в
    одну цепочку не попадают: это разные предметы, и сравнивать их по
    площади в одном кадре бессмысленно.
    """
    ranked = sorted(entries, key=lambda e: e["aspect"])
    groups, current = [], []
    for item in ranked:
        if current and item["aspect"] - current[0]["aspect"] > ASPECT_TOL:
            groups.append(current)
            current = []
        current.append(item)
    if current:
        groups.append(current)

    for group in groups:
        ceiling = None
        for item in sorted(group, key=lambda e: e["volume"], reverse=True):
            area = max_area(item["aspect"])
            if ceiling is not None:
                area = min(area, ceiling * HERO_STEP)
            item["area"] = area
            ceiling = area

    return entries


def max_area(aspect):
    """Наибольшая площадь банки, которая влезает в кадр при её пропорции."""
    box_w = HERO_MAX_W * HERO_W
    box_h = HERO_MAX_H * HERO_H
    if aspect > box_w / box_h:
        width = box_w
        height = width / aspect
    else:
        height = box_h
        width = height * aspect
    return (width * height) / (HERO_W * HERO_H)


def make_hero(jar, area):
    """Страница товара: площадь банки задана планом, форма своя."""
    aspect = jar.width / jar.height
    height = math.sqrt(area * HERO_W * HERO_H / aspect)
    width = height * aspect
    if width > HERO_MAX_W * HERO_W:
        width = HERO_MAX_W * HERO_W
        height = width / aspect
    if height > HERO_MAX_H * HERO_H:
        height = HERO_MAX_H * HERO_H
        width = height * aspect
    return place(jar, (HERO_W, HERO_H), width, height, HERO_BASELINE)


def main():
    if len(sys.argv) < 3:
        sys.exit(__doc__)

    src_dir, out_dir = sys.argv[1], sys.argv[2]
    root = os.path.dirname(os.path.abspath(__file__))
    with open(os.path.join(root, "image-volumes.json"), encoding="utf-8") as fh:
        volumes = json.load(fh)

    os.makedirs(out_dir, exist_ok=True)

    # 1. Разбираем исходники и группируем по товару (префикс до первого «-»).
    families, skipped = {}, []
    for name in sorted(os.listdir(src_dir)):
        if not name.lower().endswith(".png"):
            continue
        if name not in volumes:
            skipped.append((name, "нет в карте объёмов"))
            continue

        jar, error = cut_out(os.path.join(src_dir, name))
        if error:
            skipped.append((name, error))
            continue

        families.setdefault(name.split("-")[0], []).append(
            {
                "name": name,
                "stem": name[:-4],
                "jar": jar,
                "volume": volumes[name],
                "aspect": jar.width / jar.height,
            }
        )

    # 2. План размеров на странице товара — внутри каждого товара.
    for entries in families.values():
        hero_plan(entries)

    # 3. Рендер.
    done = 0
    for prefix in sorted(families, key=lambda p: (len(p), p)):
        for item in sorted(families[prefix], key=lambda e: e["volume"]):
            jar, stem, volume = item["jar"], item["stem"], item["volume"]

            make_card(jar, 1).save(os.path.join(out_dir, stem + "-card.png"), "PNG", optimize=True)
            make_card(jar, CARD_SCALE).save(os.path.join(out_dir, stem + "-card-2x.png"), "PNG", optimize=True)
            hero = make_hero(jar, item["area"])
            hero.save(os.path.join(out_dir, stem + "-hero.webp"), "WEBP", quality=HERO_QUALITY, method=6)

            box = hero.split()[3].point(lambda a: 255 if a > ALPHA_MIN else 0).getbbox()
            card = make_card(jar, 1)
            cbox = card.split()[3].point(lambda a: 255 if a > ALPHA_MIN else 0).getbbox()
            hw, hh = box[2] - box[0], box[3] - box[1]
            print(
                "%-4s %-18s %5.2f л  превью %3.0f%% x %3.0f%%   страница %3.0f%% x %3.0f%%  (%.0fx%.0f на экране)"
                % (
                    prefix,
                    stem,
                    volume,
                    100 * (cbox[2] - cbox[0]) / CARD_W,
                    100 * (cbox[3] - cbox[1]) / CARD_H,
                    100 * hw / HERO_W,
                    100 * hh / HERO_H,
                    hw * HERO_DISPLAY_W / HERO_W,
                    hh * HERO_DISPLAY_W / HERO_W,
                )
            )
            done += 1

    print("\nготово: %d наборов по 3 файла" % done)
    for name, why in skipped:
        print("  пропущен %-22s %s" % (name, why))


if __name__ == "__main__":
    main()
