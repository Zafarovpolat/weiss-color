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

# Заполнение кадра на странице товара: банка вписывается в кадр так, чтобы
# её бóльшая сторона занимала эту долю. Коэффициент растёт с объёмом.
#
# Почему не «по площади»: кадр героя портретный (326:480), а вёдра 2,75 и
# 10 л на фото широкие (пропорция 1,1–1,2). При подгонке по площади они
# упираются в ширину кадра и выходят МЕНЬШЕ, чем банка 0,8 л, — это и было
# замечанием клиента «0,5 л больше, чем 0,8 и 3 л». Подгонка по кадру
# держит порядок: чем больше объём, тем больше коэффициент, а форма банки
# остаётся такой, какая она на фото.
HERO_FILL_MIN, HERO_FILL_MAX = 0.92, 0.98
HERO_BASELINE = 0.975

ALPHA_MIN = 24


def fill_fraction(volume):
    """Доля кадра под банку: линейно по логарифму объёма (0,3 л → 10 л)."""
    if volume is None:
        volume = 0.8
    lo, hi = math.log(0.3), math.log(10.0)
    t = (math.log(max(volume, 0.05)) - lo) / (hi - lo)
    t = min(1.0, max(0.0, t))
    return HERO_FILL_MIN + (HERO_FILL_MAX - HERO_FILL_MIN) * t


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


def make_hero(jar, volume):
    """Страница товара: банка вписана в кадр, коэффициент растёт с объёмом."""
    aspect = jar.width / jar.height
    k = fill_fraction(volume)
    fit_w, fit_h = k * HERO_W, k * HERO_H
    if fit_w / fit_h > aspect:
        height = fit_h
        width = height * aspect
    else:
        width = fit_w
        height = width / aspect
    return place(jar, (HERO_W, HERO_H), width, height, HERO_BASELINE)


def main():
    if len(sys.argv) < 3:
        sys.exit(__doc__)

    src_dir, out_dir = sys.argv[1], sys.argv[2]
    root = os.path.dirname(os.path.abspath(__file__))
    with open(os.path.join(root, "image-volumes.json"), encoding="utf-8") as fh:
        volumes = json.load(fh)

    os.makedirs(out_dir, exist_ok=True)

    done, skipped = 0, []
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

        stem = name[:-4]
        volume = volumes[name]

        make_card(jar, 1).save(os.path.join(out_dir, stem + "-card.png"), "PNG", optimize=True)
        make_card(jar, CARD_SCALE).save(os.path.join(out_dir, stem + "-card-2x.png"), "PNG", optimize=True)
        hero = make_hero(jar, volume)
        hero.save(os.path.join(out_dir, stem + "-hero.webp"), "WEBP", quality=HERO_QUALITY, method=6)

        alpha = hero.split()[3].point(lambda a: 255 if a > ALPHA_MIN else 0)
        box = alpha.getbbox()
        card = make_card(jar, 1)
        cbox = card.split()[3].point(lambda a: 255 if a > ALPHA_MIN else 0).getbbox()
        print(
            "%-22s %5.2f л  превью %3.0f%% x %3.0f%%   страница %3.0f%% x %3.0f%%"
            % (
                name,
                volume,
                100 * (cbox[2] - cbox[0]) / CARD_W,
                100 * (cbox[3] - cbox[1]) / CARD_H,
                100 * (box[2] - box[0]) / HERO_W,
                100 * (box[3] - box[1]) / HERO_H,
            )
        )
        done += 1

    print("\nготово: %d наборов по 3 файла" % done)
    for name, why in skipped:
        print("  пропущен %-22s %s" % (name, why))


if __name__ == "__main__":
    main()
