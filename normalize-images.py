#!/usr/bin/env python3
"""Приводит фото товаров к единому виду (замечания клиента 09.12.2026).

Проблема: вырезанные банки присланы с разной «воздушной» рамкой — одна
занимает 100 % кадра, другая 51 %. Карточка каталога жёстко кадрирует
картинку в 137×200, поэтому в сетке банки выходили разного размера, а у
широких кадров обрезались бока. На карточке товара высота картинки
считалась от пропорций исходника, поэтому при смене объёма банка то
росла, то уменьшалась (0,5 л выглядела крупнее 3 л).

Что делает скрипт:
  1. обрезает прозрачные поля до содержимого (alpha > 24);
  2. масштабирует банку так, чтобы её площадь зависела только от объёма
     (таблица AREA), а не от исходного кадра;
  3. ставит банку по центру холста 1096×1600 и прижимает низ к одной
     базовой линии — все банки стоят «на одной полке»;
  4. сохраняет PNG с прозрачным фоном.

Холст 1096×1600 — это ровно 137×200 × 8, поэтому жёсткое кадрирование
weiss-card (137×200) и weiss-card-2x (274×400) ничего не отрезает.

Запуск из корня репозитория:
    python normalize-images.py <папка-с-исходниками> <папка-результат>

Карта «файл → объём» лежит в image-volumes.json (снята с сайта).
"""

import json
import os
import sys

from PIL import Image

# Холст: пропорция ровно 137:200, чтобы карточное кадрирование не резало.
CANVAS_W, CANVAS_H = 1096, 1600

# Целевая площадь банки в долях холста, по объёму фасовки.
# Значения подобраны так, чтобы 0,5 л < 0,8 л < 1,1 л < 2,75 л < 3 л < 10 л.
AREA = {
    0.3: 0.28,
    0.5: 0.32,
    0.8: 0.37,
    1.1: 0.41,
    2.75: 0.52,
    3.0: 0.64,
    10.0: 0.66,
}

# Ограничения: широкие вёдра (10 л) упираются в ширину холста.
MAX_W = 0.94
MAX_H = 0.97

# Низ банки — на этой доле высоты холста. Одна линия для всех.
BASELINE = 0.975

ALPHA_MIN = 24


def target_area(volume):
    """Площадь цели по объёму: ближайший ключ таблицы."""
    if volume is None:
        return AREA[0.8]
    key = min(AREA, key=lambda k: abs(k - volume))
    return AREA[key]


def normalize(src_path, volume):
    image = Image.open(src_path).convert("RGBA")

    alpha = image.split()[3].point(lambda a: 255 if a > ALPHA_MIN else 0)
    bbox = alpha.getbbox()
    if not bbox:
        return None, "пустая картинка"

    jar = image.crop(bbox)
    jw, jh = jar.size
    if not jw or not jh:
        return None, "нулевой размер"

    area = target_area(volume) * CANVAS_W * CANVAS_H
    aspect = jw / jh

    height = (area / aspect) ** 0.5
    width = height * aspect

    if width > MAX_W * CANVAS_W:
        width = MAX_W * CANVAS_W
        height = width / aspect
    if height > MAX_H * CANVAS_H:
        height = MAX_H * CANVAS_H
        width = height * aspect

    jar = jar.resize((max(1, round(width)), max(1, round(height))), Image.LANCZOS)

    canvas = Image.new("RGBA", (CANVAS_W, CANVAS_H), (0, 0, 0, 0))
    x = (CANVAS_W - jar.width) // 2
    y = round(BASELINE * CANVAS_H) - jar.height
    canvas.paste(jar, (x, y), jar)

    return canvas, None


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

        result, error = normalize(os.path.join(src_dir, name), volumes[name])
        if error:
            skipped.append((name, error))
            continue

        result.save(os.path.join(out_dir, name), "PNG", optimize=True)
        fill = 100.0 * (result.split()[3].getbbox()[3] - result.split()[3].getbbox()[1]) / CANVAS_H
        print("%-22s %4.1f л  высота банки %5.1f%%" % (name, volumes[name], fill))
        done += 1

    print("\nготово: %d файлов" % done)
    for name, why in skipped:
        print("  пропущен %-22s %s" % (name, why))


if __name__ == "__main__":
    main()
