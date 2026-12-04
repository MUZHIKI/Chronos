"""Build the reviewable Chronos wireframes. Run with the bundled Python runtime."""
from html import escape
from pathlib import Path
import subprocess
from tempfile import gettempdir

from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Inches, Pt, RGBColor

from wireframe_content import WIREFRAMES

ROOT = Path(__file__).resolve().parent
OUT = ROOT / 'wireframes'
QA = Path(gettempdir()) / 'chronos-lab2' / 'wireframes'
NODE = Path.home() / '.cache/codex-runtimes/codex-primary-runtime/dependencies/node'
OUT.mkdir(exist_ok=True)
QA.mkdir(parents=True, exist_ok=True)

WIDTH = 1120
X = 236
BODY = 840
LOAD_COLORS = {
    'red': ('#fbe9e8', '#87252a'),
    'yellow': ('#f9f0d9', '#704c16'),
    'green': ('#e9f3e8', '#2c6138'),
}


class Screen:
    def __init__(self, title='', role='Сотрудник', active='План недели', *, height=800, width=WIDTH):
        self.items = [
            f'<svg xmlns="http://www.w3.org/2000/svg" width="{width}" height="{height}" viewBox="0 0 {width} {height}" role="img">',
            f'<title>{escape(title)}</title>',
        ]
        self.box(1, 1, width - 2, height - 2)
        if not role:
            return

        self.box(1, 1, width - 2, 65, '#eeeeee')
        self.text(22, 43, 'CHRONOS', 25, True)
        if role == 'Гость':
            self.text(width - 22, 42, 'Доступ по email', 19, align='end')
            return

        self.text(width - 22, 42, role + ' · Выход', 19, align='end')
        self.box(1, 66, 209, height - 67, '#f7f7f7')
        nav = ['План недели', 'Мой график', 'Задачи', 'Учёт времени']
        if role == 'Руководитель':
            nav.append('Команда')
        if role == 'Администратор':
            nav = ['Участники']
        for index, name in enumerate(nav):
            y = 81 + index * 49
            if name == active:
                self.box(10, y, 191, 41, '#dddddd')
            self.text(21, y + 27, name, 20, name == active)
        self.text(X, 111, title, 30, True)

    def box(self, x, y, width, height, fill='white', stroke='#ababab', radius=4):
        self.items.append(
            f'<rect x="{x}" y="{y}" width="{width}" height="{height}" rx="{radius}" fill="{fill}" stroke="{stroke}"/>'
        )

    def text(self, x, y, value, size=20, bold=False, *, color='#252525', align='start', link=False):
        weight = '700' if bold else '400'
        decoration = ' text-decoration="underline"' if link else ''
        self.items.append(
            f'<text x="{x}" y="{y}" font-family="Arial, sans-serif" font-size="{size}" fill="{color}" '
            f'font-weight="{weight}" text-anchor="{align}"{decoration}>{escape(value)}</text>'
        )

    def heading(self, y, value, x=X):
        self.text(x, y, value, 23, True)

    def note(self, y, value, x=X):
        self.text(x, y, value, 18, color='#535353')

    def button(self, x, y, width, value, *, primary=False, disabled=False, size=19):
        fill = '#f1f1f1' if disabled else '#dddddd' if primary else '#ffffff'
        self.box(x, y, width, 42, fill)
        self.text(x + 11, y + 27, value, size, primary, color='#595959' if disabled else '#252525')

    def field(self, x, y, width, label, value, *, control='', size=19, height=39):
        self.text(x, y, label, 18, True)
        self.box(x, y + 7, width, height, '#fafafa')
        self.text(x + 10, y + 33, value, size)
        end = x + width - 12
        if control == 'date':
            self.box(end - 16, y + 17, 16, 15, '#fafafa', '#555555', 2)
            self.items.append(
                f'<path d="M {end-16},{y+22} h 16 M {end-12},{y+15} v 5 M {end-4},{y+15} v 5" '
                'fill="none" stroke="#555555" stroke-width="1.5"/>'
            )
        elif control == 'select':
            self.items.append(f'<path d="M {end-11},{y+23} l 5.5,5 l 5.5,-5" fill="none" stroke="#555555" stroke-width="1.8"/>')

    def table(self, y, title, columns, rows, *, x=X, row_height=37, size=18):
        self.heading(y, title, x)
        top = y + 11
        for row_index, row in enumerate([[label for label, _ in columns], *rows]):
            left = x
            for value, (_, width) in zip(row, columns, strict=True):
                fill = '#eeeeee' if row_index == 0 else '#ffffff'
                tone, kind = (value[1], value[2]) if isinstance(value, tuple) else ('', '')
                label = value[0] if isinstance(value, tuple) else value
                if tone:
                    fill, color = LOAD_COLORS[tone]
                else:
                    color = '#252525'
                self.box(left, top, width, row_height, fill, radius=0)
                self.text(left + 8, top + (row_height + size) // 2 - 3, label, size,
                          row_index == 0 or bool(kind), color=color, link=kind == 'link')
                left += width
            top += row_height

    def metrics(self, y, values, *, x=X, width=BODY, height=69):
        gap = 12
        card_width = (width - (len(values) - 1) * gap) // len(values)
        for index, (label, number) in enumerate(values):
            left = x + index * (card_width + gap)
            self.box(left, y, card_width, height, '#f5f5f5')
            self.text(left + 10, y + 23, label, 17)
            self.text(left + 10, y + 52, number, 23, True)

    def save(self, name):
        svg = OUT / (name + '.svg')
        svg.write_text('\n'.join(self.items + ['</svg>']), encoding='utf-8')
        subprocess.run(
            [NODE / 'bin/node', '-e',
             'require(process.argv[1])(process.argv[2],{density:144}).png().toFile(process.argv[3]).catch(error=>{console.error(error);process.exit(1)});',
             NODE / 'node_modules/sharp', svg, QA / (name + '.png')],
            check=True,
        )


def link(label):
    return label, '', 'link'


def load(label, tone):
    return label, tone, ''


def week_controls(screen, y=149):
    screen.text(X, y, 'Выбранная неделя', 20, True)
    screen.text(X, y + 26, 'Предыдущая неделя', 17, link=True)
    screen.text(X + 185, y + 26, 'Следующая неделя', 17, link=True)


DAY_COLUMNS = [('День', 58), ('Доступно, ч', 115), ('План, ч', 81), ('Остаток, ч', 108),
               ('Дефицит, ч', 116), ('Загрузка', 164), ('Действие', 198)]
OVERLOADED_ROWS = [
    (link('Пн'), '4', '5', '−1', '1', load('125% · перегрузка', 'red')),
    (link('Вт'), '4', '5', '−1', '1', load('125% · перегрузка', 'red')),
    (link('Ср'), '0', '2', '−2', '2', load('Перегрузка', 'red')),
]

s = Screen('Вход в рабочую область', 'Гость', height=559)
s.text(248, 115, 'Вход в рабочую область', 31, True)
s.box(248, 143, 624, 378, '#fafafa')
s.heading(182, 'Учётные данные', 276)
s.field(276, 222, 568, 'Email', 'vladimir@chronos.test')
s.field(276, 294, 568, 'Пароль', '•••••••')
s.button(276, 355, 568, 'Войти', primary=True)
s.note(440, 'Разделы откроются по роли учётной записи.', 276)
s.note(467, 'После пяти ошибок вход блокируется на 15 минут.', 276)
s.save('01-login')

s = Screen('Мой план недели', height=907)
week_controls(s)
s.button(844, 134, 232, 'Создать задачу', primary=True)
s.heading(223, 'Итоги недели')
s.metrics(235, [('Доступно по графику', '16 ч'), ('План задач', '20 ч'), ('Свободно', '0 ч'), ('Дефицит', '4 ч')])
s.text(X, 335, 'Остаток недели  −4 ч', 20, True)
s.text(507, 335, 'Загрузка недели  125% · перегрузка', 20, True)
week_rows = [(*row, link('Открыть перегрузку')) for row in OVERLOADED_ROWS] + [
    (link('Чт'), '4', '4', '0', '0', load('100% · в пределах', 'yellow'), '—'),
    (link('Пт'), '4', '4', '0', '0', load('100% · в пределах', 'yellow'), '—'),
    (link('Сб'), '0', '0', '0', '0', 'Нет рабочих часов', '—'),
    (link('Вс'), '0', '0', '0', '0', 'Нет рабочих часов', '—'),
]
s.table(374, 'Загрузка по дням', DAY_COLUMNS, week_rows, row_height=36, size=17)
s.box(X, 692, BODY, 181, '#f8f8f8')
s.heading(721, 'Причина перегрузки · среда', X + 12)
s.note(748, 'Доступно 0 ч · запланировано 2 ч · дефицит 2 ч', X + 12)
s.button(795, 707, 267, 'Изменить доступные часы', size=18)
s.table(776, 'Задачи, запланированные на этот день',
        [('Задача', 670), ('План, ч', 146)],
        [(link('CHR-12 · Настроить интеграцию API'), '1'), (link('CHR-15 · Проверить отчёт'), '1')],
        x=X + 12, row_height=26, size=16)
s.save('02-week')

s = Screen('Мой график', active='Мой график', height=977)
week_controls(s)
s.text(1076, 149, 'Недельный шаблон', 19, True, align='end', link=True)
working_hours = '09:00–11:00 · 13:00–15:00'
s.table(214, 'Доступность по дням',
        [('День и дата', 206), ('Рабочие интервалы', 335), ('Доступно, ч', 153), ('Действие', 146)],
        [('Понедельник', working_hours, '4', link('Изменить')),
         ('Вторник', working_hours, '4', link('Изменить')),
         ('Среда', 'Нет интервалов', '0', link('Изменить')),
         ('Четверг', working_hours, '4', link('Изменить')),
         ('Пятница', working_hours, '4', link('Изменить')),
         ('Суббота', 'Нет интервалов', '0', link('Изменить')),
         ('Воскресенье', 'Нет интервалов', '0', link('Изменить'))],
        row_height=32, size=18)
s.box(X, 500, BODY, 453, '#f8f8f8')
s.heading(533, 'Разовое изменение доступности', X + 14)
s.text(1061, 533, 'Закрыть правку', 18, align='end', link=True)
s.text(X + 14, 564, 'Дата изменения', 18)
s.text(413, 564, 'Среда выбранной недели', 18, True)
s.text(X + 14, 599, 'Новое изменение', 19, True)
s.field(X + 14, 627, 275, 'Вид изменения', 'Разовые часы', control='select')
s.field(541, 627, 520, 'Связанная задача (необязательно)', 'CHR-12 · Настроить интеграцию API', control='select')
s.note(692, 'Разовый рабочий интервал', X + 14)
s.field(X + 14, 717, 215, 'Начало', '09:00')
s.field(481, 717, 215, 'Конец', '12:00')
s.table(797, 'Сводка изменения по дате и неделе',
        [('Период', 307), ('Доступно, ч', 181), ('План, ч', 150), ('Дефицит, ч', 173)],
        [('Выбранная среда', '0 → 3', '2', '2 → 0'), ('Неделя выбранной даты', '16 → 19', '20', '4 → 1')],
        x=X + 14, row_height=27, size=17)
s.button(X + 14, 900, 194, 'Сводка изменения', size=18)
s.button(456, 900, 297, 'Сохранить изменение на дату', primary=True, size=18)
s.button(765, 900, 194, 'Отменить правку', size=18)
s.save('03-schedule')

s = Screen('Задача CHR-12', 'Руководитель', 'Задачи', height=950)
s.heading(148, 'Основные сведения о задаче')
s.field(X, 179, BODY, 'Название задачи', 'Настроить интеграцию API')
s.field(X, 246, BODY, 'Описание задачи', 'Добавить запросы, обработку ошибок и проверку интеграции.')
s.field(X, 313, 412, 'Срок выполнения', 'Пятница выбранной недели', control='date')
s.field(664, 313, 412, 'Исполнитель', 'Владимир', control='select')
s.field(X, 380, 412, 'Приоритет', 'Высокий', control='select')
s.field(664, 380, 412, 'Статус задачи', 'Запланирована', control='select')
s.heading(470, 'Оценка трудоёмкости')
s.field(X, 501, 240, 'Оценка, ч', '5,00')
s.button(489, 505, 197, 'Оценить с ИИ')
s.table(588, 'Дневной план задачи', [('Дата', 210), ('Пн', 126), ('Вт', 126), ('Ср', 126), ('Чт', 126), ('Пт', 126)],
        [('Часы по плану', '1', '1', '1', '1', '1')], row_height=34)
s.note(691, 'Распределено 5 из 5 ч.', X)
s.text(530, 691, 'Добавить дату в дневной план', 18, link=True)
s.heading(738, 'Загрузка исполнителя с этой задачей')
s.text(X, 767, 'Доля задачи в неделе', 19)
s.text(439, 767, '31,25% · есть запас', 18, color='#2c6138')
s.text(637, 767, 'Общая загрузка недели', 19)
s.text(862, 767, '125% · перегрузка', 18, color='#87252a')
s.text(X, 793, 'Остаток до срока с начала выбранной недели −4 ч', 19)
s.note(819, 'В среду доступно 0 ч. На этот день запланировано 2 ч по всем задачам.')
s.button(X, 848, 176, 'Сводка плана')
s.button(423, 848, 280, 'Сохранить задачу и план', primary=True, disabled=True)
s.button(715, 848, 272, 'Отменить правку задачи')
s.text(X, 923, 'Перейти к учёту времени', 18, link=True)
s.save('04-task')

s = Screen('Оценка трудоёмкости с ИИ', active='Задачи', height=624)
s.text(X, 151, 'Задача CHR-12 · Настроить интеграцию API', 20)
s.box(X, 171, BODY, 174, '#f8f8f8')
s.heading(205, 'Рекомендация ИИ', X + 15)
s.text(X + 15, 243, 'Предлагаемый диапазон 4–6 ч', 24, True)
s.note(278, 'Расчёт учитывает запросы API, обработку ошибок и проверку интеграции.', X + 15)
s.note(309, 'Истории выполненных задач с учтённым временем пока нет.', X + 15)
s.heading(392, 'Оценка для черновика')
s.field(X, 424, 308, 'Выбранная оценка, ч', '5,00')
s.button(559, 429, 371, 'Перенести оценку в черновик', primary=True)
s.note(511, 'После переноса распределите часы по дням и сохраните задачу.')
s.button(X, 549, 319, 'Вернуться в карточку задачи')
s.save('05-ai-estimate')

s = Screen('Корректировка плана', 'Руководитель', 'Команда', height=744)
s.heading(149, 'Перегруженный день')
s.text(X, 181, 'Исполнитель  Владимир', 19)
s.text(587, 181, 'Дата перегрузки  Понедельник', 19)
s.field(X, 216, BODY, 'Задача для корректировки', 'CHR-12 · Настроить интеграцию API', control='select')
s.heading(307, 'Варианты изменения плана')
s.button(X, 323, 307, 'Предложить исполнителя')
s.button(554, 323, 500, 'Проверить перенос на следующий день', primary=True)
s.box(X, 388, BODY, 229, '#f8f8f8')
s.text(X + 13, 420, 'Перенос 1 ч с понедельника на следующий день', 20, True)
s.table(455, 'Загрузка до и после предлагаемого изменения',
        [('День', 147), ('Доступно, ч', 115), ('План, ч', 90), ('Дефицит, ч', 114), ('Загрузка до', 172), ('Загрузка после', 174)],
        [('Понедельник', '4', '5 → 4', '1 → 0', load('125% · перегрузка', 'red'), load('100% · в пределах', 'yellow')),
         ('Вторник', '4', '5 → 6', '1 → 2', load('125% · перегрузка', 'red'), load('150% · перегрузка', 'red'))],
        x=X + 13, row_height=33, size=16)
s.text(X + 13, 594, 'Вариант отклонён. Дефицит вторника увеличивается с 1 до 2 ч.', 18, True, color='#87252a')
s.button(X, 635, 341, 'Сохранить выбранный вариант', disabled=True)
s.button(590, 635, 432, 'Редактировать задачу вручную')
s.text(X, 713, 'Вернуться к сводке команды', 18, link=True)
s.save('06-ai-planning')

s = Screen('Загрузка команды', 'Руководитель', 'Команда', height=802)
week_controls(s)
s.table(215, 'Сводка загрузки команды за неделю',
        [('Участник', 178), ('Доступно, ч', 126), ('План, ч', 90), ('Остаток, ч', 116), ('Дефицит, ч', 128), ('Загрузка', 202)],
        [(link('Владимир'), '16', '20', '−4', '4', load('125% · перегрузка', 'red')),
         (link('Эльмир'), '20', '10', '10', '0', load('50% · в пределах', 'yellow'))],
        row_height=37, size=18)
s.text(X, 367, 'Показать всех участников', 18, link=True)
s.heading(412, 'Участник · Владимир')
s.text(808, 412, 'Показать все дни', 18, link=True)
s.table(450, 'Загрузка участника по дням', DAY_COLUMNS,
        [(*row, link('Разобрать перегрузку')) for row in OVERLOADED_ROWS], row_height=37, size=17)
s.table(662, 'Задачи за понедельник',
        [('Задача', 660), ('План, ч', 180)],
        [(link('CHR-12 · Настроить интеграцию API'), '1'), (link('CHR-15 · Проверить отчёт'), '4')],
        row_height=34)
s.save('07-team')

s = Screen('Учёт времени', active='Учёт времени', height=799)
s.field(X, 150, 560, 'Задача для учёта времени', 'CHR-12 · Настроить интеграцию API', control='select')
s.box(X, 215, BODY, 90, '#f8f8f8')
s.heading(246, 'Таймер задачи', X + 13)
s.text(X + 13, 278, 'Идёт запись · 00:42:15', 21, True)
s.button(731, 239, 330, 'Остановить и записать', primary=True)
s.heading(348, 'Сводка времени по задаче')
s.metrics(361, [('Оценка', '5 ч'), ('Учтено', '3 ч'), ('Отклонение от оценки', '−2 ч (−40%)')])
s.table(475, 'Мои записи времени',
        [('Дата', 167), ('Начало и конец', 243), ('Учтено, ч', 159), ('Действия', 271)],
        [('Четверг', '09:00–11:00', '2', link('Изменить / Удалить')),
         ('Пятница', '09:00–10:00', '1', link('Изменить / Удалить'))], row_height=35)
s.heading(628, 'Ручная запись времени')
s.field(X, 662, 266, 'Дата', 'Пятница', control='date')
s.field(515, 662, 265, 'Начало', '13:00')
s.field(793, 662, 283, 'Конец', '14:00')
s.button(X, 730, 315, 'Добавить ручную запись', primary=True)
s.button(565, 730, 207, 'Отменить ввод')
s.save('08-time')

s = Screen('Участники и роли', 'Администратор', 'Участники', height=702)
s.table(155, 'Участники команды',
        [('Участник', 183), ('Email', 280), ('Роль', 191), ('Действие', 186)],
        [('Владимир', 'vladimir@chronos.test', 'Сотрудник', link('Изменить роль')),
         ('Эльмир', 'elmir@chronos.test', 'Руководитель', link('Изменить роль'))], row_height=38)
s.text(X, 315, 'Показать всех участников', 18, link=True)
s.heading(371, 'Новое приглашение')
s.field(X, 404, BODY, 'Email приглашённого', 'new@example.test')
s.field(X, 474, 395, 'Роль приглашённого', 'Сотрудник', control='select')
s.button(646, 478, 309, 'Создать приглашение', primary=True)
s.table(574, 'Приглашения',
        [('Email', 280), ('Роль', 170), ('Статус', 221), ('Действие', 169)],
        [('new@example.test', 'Сотрудник', 'Ожидает принятия', link('Принять в демо'))], row_height=38)
s.note(680, 'В демо принятие приглашения добавляет участника в список.')
s.save('09-members')

s = Screen('Мой план недели на узком экране', '', height=808, width=840)
s.box(36, 24, 360, 762, '#ffffff')
s.box(36, 24, 360, 50, '#eeeeee')
s.text(49, 56, '☰  Chronos', 21, True)
s.text(381, 56, 'Сотрудник · Выход', 15, align='end')
s.heading(110, 'Мой план недели', 52)
s.text(52, 140, 'Выбранная неделя', 18, True)
s.text(52, 166, 'Предыдущая неделя', 15, link=True)
s.text(221, 166, 'Следующая неделя', 15, link=True)
s.heading(201, 'Итоги недели', 52)
s.text(52, 227, 'Доступно 16 ч · план 20 ч', 17)
s.text(52, 250, 'Свободно 0 ч · дефицит 4 ч', 17)
s.text(52, 273, 'Остаток недели −4 ч', 17)
s.text(52, 296, 'Загрузка недели 125% · перегрузка', 17)
s.button(52, 315, 328, 'Создать задачу', primary=True)
s.heading(393, 'Загрузка по дням', 52)
for index, (weekday, hours, deficit) in enumerate([
    ('Пн', 'Доступно 4 ч · план 5 ч · остаток −1 ч', '125% · дефицит 1 ч'),
    ('Вт', 'Доступно 4 ч · план 5 ч · остаток −1 ч', '125% · дефицит 1 ч'),
    ('Ср', 'Доступно 0 ч · план 2 ч · остаток −2 ч', 'Дефицит 2 ч'),
]):
    y = 407 + index * 119
    s.box(52, y, 328, 109)
    s.text(64, y + 24, weekday + ' · перегрузка', 18, True)
    s.text(64, y + 47, hours, 16)
    s.text(64, y + 70, deficit, 17, color='#87252a')
    s.text(64, y + 94, 'Открыть перегрузку', 17, True, link=True)
s.heading(90, 'Веб-интерфейс на 360 px', 435)
s.note(128, 'Меню открывает разделы Chronos.', 435)
s.note(160, 'Действие относится к дню в карточке.', 435)
s.note(192, 'Остальные дни ниже по странице.', 435)
s.save('10-mobile')
doc=Document()
sec=doc.sections[0]
sec.page_width=Inches(8.5);sec.page_height=Inches(11)
sec.top_margin=Inches(.65);sec.bottom_margin=Inches(.65)
sec.left_margin=sec.right_margin=Inches(.7)
for name in ['Normal','Title','Subtitle','Heading 1','Heading 2']:
    st=doc.styles[name];st.font.name='Arial';st.font.color.rgb=RGBColor(0,0,0)
    st.font.size=Pt(11 if name=='Normal' else 20 if name in ['Title','Heading 1'] else 13)
    st.paragraph_format.space_after=Pt(8)
    if st.element.pPr is not None:
        for border in list(st.element.pPr.findall(qn('w:pBdr'))): st.element.pPr.remove(border)
doc.styles['Normal'].paragraph_format.line_spacing=1.12
doc.add_paragraph('Chronos',style='Title')
doc.add_paragraph('Лабораторная работа 2',style='Subtitle')
doc.add_paragraph('Макеты экранов для согласования интерфейса',style='Heading 1')
doc.add_paragraph('Chronos помогает распределять задачи по личным рабочим графикам. На макетах показаны три роли, их действия и результат сохранения. Одни и те же дни и часы прослеживаются от личного графика до сводки команды.')
doc.add_paragraph('Переходы по сценариям',style='Heading 2')
for line in [
    'Основной сценарий. Руководитель открывает команду (WF 07), выбирает перегруженный день (WF 06) и меняет исполнителя вручную в карточке (WF 04). В сводке плана он проверяет часы и сохраняет изменение и видит пересчитанную загрузку.',
    'Альтернативный сценарий. Из того же дня руководитель запрашивает рекомендацию (WF 06). Допустимый вариант можно подтвердить. Если возрастёт дефицит одного из дней, видны причина отказа и ручная правка.',
    'Исключение. При тайм-ауте на WF 06 появляется сообщение. Руководитель открывает карточку для ручной правки или возвращается к сводке с прежним планом.',
    'Личный график. Сотрудник нажимает «Изменить» напротив нужного дня (WF 03) и добавляет часы или отсутствие на дату строки. Сохранённые часы сразу видны в графике и плане недели (WF 02).',
    'Другие переходы. Оценка в WF 05 заполняет черновик WF 04. Из сохранённой задачи доступен таймер WF 08. Администратор после входа переходит к участникам и приглашениям в WF 09.',
]: doc.add_paragraph(line)
doc.add_paragraph('Узкий экран',style='Heading 2')
doc.add_paragraph('WF 10 показывает представление для ширины 360 px. На 768 px используется компактное меню, на 1440 px — боковая навигация. Часы, процент и текстовый статус сохраняют смысл при любом размере экрана (NFR-04 и NFR-05).')
for name, (title,refs,note,check) in WIREFRAMES.items():
    doc.add_page_break()
    doc.add_paragraph(title,style='Heading 1')
    doc.add_paragraph(refs)
    doc.add_picture(str(QA/f'{name}.png'),width=Inches(7.1))
    doc.add_paragraph(note)
    doc.add_paragraph('Что проверить на этом экране',style='Heading 2')
    doc.add_paragraph(check)
foot=sec.footer.paragraphs[0];foot.alignment=WD_ALIGN_PARAGRAPH.RIGHT
field=OxmlElement('w:fldSimple');field.set(qn('w:instr'),'PAGE');foot._p.append(field)
doc.core_properties.title='Chronos Макеты интерфейса Лабораторная работа 2'
doc.core_properties.author='Нуруллин Эльмир; Душкин Владимир'
doc.save(ROOT/'Chronos_ЛР2_макеты.docx')
print(f'Created {len(WIREFRAMES)} SVG wireframes and DOCX')
