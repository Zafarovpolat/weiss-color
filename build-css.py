#!/usr/bin/env python3
"""Собирает базовые CSS темы в один файл css/base.bundle.css.

Зачем: до 11 блокирующих <link> на страницу (7 базовых + экран + wp.css).
Браузер не начинает отрисовку, пока не получит все, поэтому один файл
вместо семи заметно сокращает путь до первой отрисовки (замечание аудита P1).

Правила:
  * источник истины — отдельные файлы css/*.css, бандл производный;
  * порядок файлов фиксирован и совпадает с порядком подключения;
  * тема подключает бандл, только если он не старше самого свежего
    исходника (см. weiss_enqueue_base_styles() в inc/enqueue.php),
    поэтому забытая сборка не ломает вёрстку — просто грузятся файлы;

Запуск из корня репозитория:  python build-css.py
"""

import os
import sys

ROOT = os.path.dirname(os.path.abspath(__file__))
CSS_DIR = os.path.join(ROOT, "03_wp", "wp-content", "themes", "weiss-color", "css")
ORDER = ["reset", "variables", "base", "layout", "components", "responsive", "modals"]
OUT = os.path.join(CSS_DIR, "base.bundle.css")


def main():
    if not os.path.isdir(CSS_DIR):
        sys.exit("Не найден каталог стилей: %s" % CSS_DIR)

    missing = [n for n in ORDER if not os.path.exists(os.path.join(CSS_DIR, n + ".css"))]
    if missing:
        sys.exit("Нет исходников: %s" % ", ".join(missing))

    parts = [
        "/* Собран автоматически: python build-css.py — не править руками.\n"
        "   Источник истины — отдельные файлы css/*.css (порядок ниже).\n"
        "   Тема подключает этот файл только если он не старше исходников. */\n"
    ]

    newest = 0
    for name in ORDER:
        path = os.path.join(CSS_DIR, name + ".css")
        newest = max(newest, os.path.getmtime(path))
        with open(path, "r", encoding="utf-8") as fh:
            body = fh.read()
        parts.append("\n/* ==== %s.css ==== */\n" % name)
        parts.append(body.rstrip("\n") + "\n")

    content = "".join(parts)

    with open(OUT, "w", encoding="utf-8", newline="\n") as fh:
        fh.write(content)

    # Время файла — не раньше самого свежего исходника: тема сравнивает mtime.
    os.utime(OUT, (newest, newest))

    size = len(content.encode("utf-8"))
    print("base.bundle.css: %d файлов, %.1f КБ" % (len(ORDER), size / 1024))


if __name__ == "__main__":
    main()
