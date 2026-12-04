"""Draw an editable SVG and a PNG preview using only Pillow."""
from pathlib import Path
from html import escape
from PIL import Image, ImageDraw, ImageFont

OUT = Path(__file__).resolve().parent
WIDTH, HEIGHT = 1900, 1500
im = Image.new('RGB', (WIDTH, HEIGHT), '#ffffff')
draw = ImageDraw.Draw(im)
svg = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{WIDTH}" height="{HEIGHT}" viewBox="0 0 {WIDTH} {HEIGHT}">',
       '<rect width="100%" height="100%" fill="white"/>']
INK = '#162b45'
BLUE = '#436d99'


def text(x, y, lines, size=25, bold=False, color=INK, align='center'):
    if isinstance(lines, str):
        lines = [lines]
    font = ImageFont.truetype('/System/Library/Fonts/Supplemental/Arial' + (' Bold' if bold else '') + '.ttf', size)
    for i, line in enumerate(lines):
        cy = y + i * (size + 9)
        draw.text((x, cy), line, font=font, fill=color, anchor='mm' if align == 'center' else 'lm')
        svg.append(f'<text x="{x}" y="{cy}" text-anchor="{"middle" if align == "center" else "start"}" dominant-baseline="central" font-family="Arial, sans-serif" font-size="{size}" font-weight="{"700" if bold else "400"}" fill="{color}">{escape(line)}</text>')


def box(x, y, w, h, title, body=(), fill='#f0f5fc', border='#8ba7c5', title_size=28):
    draw.rounded_rectangle((x, y, x+w, y+h), radius=18, fill=fill, outline=border, width=2)
    svg.append(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="18" fill="{fill}" stroke="{border}" stroke-width="2"/>')
    text(x+w/2, y+(26 if h < 90 else 35), title, title_size, True)
    if body:
        text(x+w/2, y+(56 if h < 90 else 78), body, 24)


def line(points, color=BLUE):
    draw.line(points, fill=color, width=3, joint='curve')
    coords = ' '.join(f'{x},{y}' for x,y in points)
    svg.append(f'<polyline points="{coords}" fill="none" stroke="{color}" stroke-width="3" stroke-linejoin="round"/>')


# Each node has exactly one parent. Lines mean inclusion only.
groups = [
    ('Пользовательский', 'интерфейс', [
        '1.1 Загрузка файлов и выбор настроек',
        '1.2 Просмотр заданий и результатов',
        '1.3 Интерфейс поиска по тексту']),
    ('API, доступ', 'и загрузка', [
        '2.1 Проверка прав доступа',
        '2.2 Управление загрузкой по частям',
        '2.3 REST API файлов и заданий']),
    ('Управление', 'обработкой', [
        '3.1 Создание задания и плана этапов',
        '3.2 Отмена обработки',
        '3.3 Запуск этапов и восстановление задач']),
    ('Очередь', 'заданий', [
        '4.1 Приоритетные очереди — Redis',
        '4.2 Доставка и повтор задач — Celery']),
    ('Фоновая обработка', 'медиафайлов', [
        '5.1 Проверка файла — FFprobe / FFmpeg',
        '5.2 Транскодирование — FFmpeg',
        '5.3 Создание превью — FFmpeg',
        '5.4 Распознавание речи — faster-whisper']),
    ('Хранение данных', 'и поиск', [
        '6.1 Метаданные и состояния — PostgreSQL',
        '6.2 Медиафайлы — S3-хранилище',
        '6.3 Полнотекстовый поиск — PostgreSQL']),
    ('Отслеживание', 'прогресса', [
        '7.1 Учёт этапов и процента выполнения',
        '7.2 Передача прогресса — SSE']),
    ('Уведомления', '', [
        '8.1 Уведомления пользователю — SSE',
        '8.2 Уведомления внешним системам — webhook',
        '8.3 История и повторы доставки']),
]
leaf_h, leaf_gap, group_gap = 64, 12, 42
y = 200
layout = []
for i, (title, subtitle, leaves) in enumerate(groups, 1):
    h = len(leaves) * leaf_h + (len(leaves)-1) * leaf_gap
    layout.append((i, title, subtitle, leaves, y, h))
    y += h + group_gap
HEIGHT = y + 50
# Reinitialize the canvas to fit the complete hierarchy.
im = Image.new('RGB', (WIDTH, HEIGHT), '#ffffff')
draw = ImageDraw.Draw(im)
svg = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{WIDTH}" height="{HEIGHT}" viewBox="0 0 {WIDTH} {HEIGHT}">',
       '<rect width="100%" height="100%" fill="white"/>']
centres = [gy+h/2 for _, _, _, _, gy, h in layout]
root_cy = (centres[0]+centres[-1])/2
line([(375, root_cy), (450, root_cy)])
line([(450, centres[0]), (450, centres[-1])])
for i, title, subtitle, leaves, gy, h in layout:
    cy = gy+h/2
    line([(450, cy), (530, cy)])
    line([(950, cy), (1030, cy)])
    first, last = gy+leaf_h/2, gy+h-leaf_h/2
    line([(1030, first), (1030, last)])
    for j, leaf in enumerate(leaves):
        ly = gy+j*(leaf_h+leaf_gap)
        line([(1030, ly+leaf_h/2), (1100, ly+leaf_h/2)])
        draw.rounded_rectangle((1100, ly, 1840, ly+leaf_h), radius=10, fill='#f7f9fc', outline='#a4b4c8', width=2)
        svg.append(f'<rect x="1100" y="{ly}" width="740" height="{leaf_h}" rx="10" fill="#f7f9fc" stroke="#a4b4c8" stroke-width="2"/>')
        text(1120, ly+leaf_h/2, leaf, 25, align='left')
    fill, border = ('#fff2ee', '#ce9788') if i == 4 else ('#edf3fb', '#8ba7c5')
    draw.rounded_rectangle((530, cy-52, 950, cy+52), radius=14, fill=fill, outline=border, width=2)
    svg.append(f'<rect x="530" y="{cy-52}" width="420" height="104" rx="14" fill="{fill}" stroke="{border}" stroke-width="2"/>')
    text(740, cy-18 if subtitle else cy, f'{i}. {title}', 27, True)
    if subtitle:
        text(740, cy+20, subtitle, 27, True)

root_y = root_cy-120
# The root is the system; no users, external systems or flow arrows appear.
draw.rounded_rectangle((35, root_y, 375, root_y+240), radius=18, fill='#e6edf7', outline='#6482a8', width=3)
svg.append(f'<rect x="35" y="{root_y}" width="340" height="240" rx="18" fill="#e6edf7" stroke="#6482a8" stroke-width="3"/>')
text(205, root_y+57, ['Система фоновой', 'обработки', 'медиафайлов'], 30, True)
text(205, root_y+193, 'Вариант 2', 25, color='#53667d')
text(950, 66, 'Структурная схема проекта', 43, True)
text(950, 122, 'Иерархия подсистем и модулей • Стек с Redis', 28, color='#53667d')
text(950, HEIGHT-42, 'Линия обозначает вхождение в состав родительской подсистемы.', 25, color='#53667d')
svg.append('</svg>')
(OUT / 'structure.svg').write_text('\n'.join(svg))
im.save(OUT / 'structure.png')

# Generate the same strict tree in Mermaid; every non-root node has one parent.
mmd = ['flowchart LR', '    ROOT["Система фоновой обработки медиафайлов"]']
for i, title, subtitle, leaves, _, _ in layout:
    label = f'{i}. {title} {subtitle}'.strip()
    mmd += [f'    S{i}["{label}"]', f'    ROOT --- S{i}']
    for j, leaf in enumerate(leaves, 1):
        mmd += [f'    S{i}_{j}["{leaf}"]', f'    S{i} --- S{i}_{j}']
(OUT / 'structure.mmd').write_text('\n'.join(mmd) + '\n')
print(f'Saved strict tree: {WIDTH} × {HEIGHT}, 1 root, {len(groups)} subsystems, {sum(len(g[2]) for g in groups)} modules')
