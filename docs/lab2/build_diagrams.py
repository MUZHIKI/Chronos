"""Build Chronos diagrams as editable SVGs, plus PNGs for the Word report."""
from html import escape
from pathlib import Path
import subprocess
import tempfile

from er_model import draw_er

ROOT = Path(__file__).resolve().parent
OUT = ROOT / "diagrams"
PNG = Path(tempfile.gettempdir()) / "chronos-lab2" / "diagrams"
RUNTIME = Path.home() / ".cache/codex-runtimes/codex-primary-runtime/dependencies/node"
INK, LINE, LIGHT = "#20364a", "#445d70", "#f1f6f7"
OUT.mkdir(exist_ok=True)
PNG.mkdir(parents=True, exist_ok=True)


class Diagram:
    def __init__(self, width, height, name):
        self.width, self.height = width, height
        self.parts = [f'<title>{escape(name)}</title>', '<defs><marker id="arrow" viewBox="0 0 12 10" markerWidth="11" markerHeight="10" refX="11" refY="5" orient="auto" markerUnits="userSpaceOnUse"><path d="M0 0 L11 5 L0 10 z" fill="#445d70"/></marker></defs>',
                      f'<rect width="{width}" height="{height}" fill="white"/>']

    def text(self, x, y, value, size=24, bold=False, align="start", color=INK):
        self.parts.append(f'<text x="{x}" y="{y}" text-anchor="{align}" font-family="Arial, sans-serif" font-size="{size}" font-weight="{700 if bold else 400}" fill="{color}">{escape(value)}</text>')

    def rect(self, x, y, w, h, fill=LIGHT, radius=8, stroke=LINE):
        self.parts.append(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="{radius}" fill="{fill}" stroke="{stroke}" stroke-width="2"/>')

    def path(self, points, arrow=False):
        coords = " ".join(f"{x},{y}" for x, y in points)
        head = ' marker-end="url(#arrow)"' if arrow else ""
        self.parts.append(f'<polyline points="{coords}" fill="none" stroke="{LINE}" stroke-width="2.6" stroke-linejoin="round"{head}/>')

    def dot(self, x, y, r, fill=INK, stroke=INK):
        self.parts.append(f'<circle cx="{x}" cy="{y}" r="{r}" fill="{fill}" stroke="{stroke}" stroke-width="2.5"/>')

    def save(self, name):
        path = OUT / f"{name}.svg"
        svg = f'<svg xmlns="http://www.w3.org/2000/svg" width="{self.width}" height="{self.height}" viewBox="0 0 {self.width} {self.height}">' + "\n".join(self.parts) + "</svg>"
        path.write_text(svg + "\n", encoding="utf-8")
        raster = "require(process.argv[1])(process.argv[2],{density:216}).png().toFile(process.argv[3]).catch(e=>{console.error(e);process.exit(1)})"
        subprocess.run([RUNTIME / "bin/node", "-e", raster, RUNTIME / "node_modules/sharp", path, PNG / f"{name}.png"], check=True)


def structure():
    d = Diagram(1080, 690, "Состав Chronos и направления вызовов")
    d.rect(353, 14, 710, 500, "#fafcfc", 12)
    d.text(375, 49, "Сервер Chronos · Laravel", 23, True)
    def box(x, y, w, title, lines, fill=LIGHT):
        d.rect(x, y, w, 96, fill)
        d.text(x + w/2, y+36, title, 24, True, "middle")
        for i, s in enumerate(lines):
            d.text(x+w/2, y+64+23*i, s, 20, align="middle")
    box(14, 80, 272, "Веб-интерфейс", ["Формы и навигация"], "#fff")
    box(405, 80, 310, "HTTP API", ["Сессия, права,", "проверка полей"])
    box(405, 237, 310, "Модули приложения", ["График, задачи, время,", "участники и рекомендации"])
    box(776, 237, 259, "Расчёт плана", ["Доступность, дефицит,", "проверка переноса"])
    box(405, 395, 310, "Шлюз ИИ", ["Запрос и разбор ответа"])
    box(776, 395, 259, "Доступ к данным", ["Модели Eloquent"])
    box(14, 395, 272, "Внешняя модель", ["Оценки и предложения"], "#fff")
    box(755, 565, 300, "PostgreSQL", ["Графики, задачи", "и записи времени"], "#fff")
    for points in [[(286,128),(405,128)],[(560,176),(560,237)],[(715,285),(776,285)],[(496,333),(496,395)],
                   [(650,333),(650,360),(905,360),(905,395)],[(405,443),(286,443)],[(905,491),(905,565)]]:
        d.path(points, True)
    d.text(325, 111, "HTTPS", 18, align="middle")
    d.text(325, 426, "HTTPS", 18, align="middle")
    d.text(920, 545, "SQL", 19)
    d.save("01-structure")


def system_tree():
    d = Diagram(1080, 710, "Дерево состава Chronos")
    branches = [
        ("Веб-интерфейс", ["План недели и график", "Задачи и оценка", "Команда и корректировка",
                            "Учёт времени", "Участники и роли"]),
        ("Серверная часть", ["Вход и проверка прав", "Графики и задачи", "Расчёт загрузки",
                             "Учёт времени", "Команда и роли", "Шлюз ИИ"]),
    ]
    centers = [292, 788]
    d.path([(540, 96), (540, 131)])
    d.path([(centers[0], 131), (centers[-1], 131)])
    for center in centers:
        d.path([(center, 131), (center, 169)])
    d.rect(390, 18, 300, 78, "#dce9ee")
    d.text(540, 53, "Chronos", 30, True, "middle")
    d.text(540, 78, "Система планирования", 19, align="middle")

    for center, (name, modules) in zip(centers, branches):
        left = center - 212
        first_y = 288
        step = 66
        row_height = 52
        trunk = left + 16
        last_midpoint = first_y + step * (len(modules) - 1) + row_height // 2
        d.path([(center, 235), (center, 260), (trunk, 260), (trunk, last_midpoint)])
        d.rect(left, 169, 424, 66)
        d.text(center, 210, name, 23, True, "middle")
        for index, module in enumerate(modules):
            y = first_y + step * index
            d.path([(trunk, y + row_height // 2), (left + 38, y + row_height // 2)])
            d.rect(left + 38, y, 386, row_height, "#fff")
            d.text(left + 54, y + 33, module, 22)
    d.save("01b-system-tree")


def use_cases():
    d = Diagram(1050, 790, "Варианты использования Chronos")
    d.rect(312, 13, 718, 762, "#fff", 4)
    d.text(671, 53, "Chronos", 27, True, "middle")
    def actor(x, y, name):
        d.dot(x, y-31, 15, "white", LINE)
        d.path([(x,y-16),(x,y+29)])
        d.path([(x-29,y),(x+29,y)])
        d.path([(x-24,y+57),(x,y+29),(x+24,y+57)])
        d.text(x, y+87, name, 23, True, "middle")
    employee, manager, admin = 245, 511, 691
    for y, name in [(employee,"Сотрудник"),(manager,"Руководитель"),(admin,"Администратор")]:
        actor(155,y,name)
    d.path([(126,manager),(48,manager),(48,employee),(111,employee)])
    d.parts.append(f'<polygon points="110,{employee-9} 126,{employee} 110,{employee+9}" fill="white" stroke="{LINE}" stroke-width="2.5"/>')
    goals = [(employee,104,"Настроить личный график"),(employee,192,"Планировать свои задачи"),(employee,280,"Посмотреть личную загрузку"),
             (employee,368,"Учесть время по задаче"),(manager,474,"Посмотреть загрузку команды"),
             (manager,562,"Скорректировать план команды"),(admin,690,"Управлять участниками и ролями")]
    for actor_y, y, label in goals:
        d.path([(184,actor_y),(371,y)])
        d.parts.append(f'<ellipse cx="673" cy="{y}" rx="302" ry="34" fill="{LIGHT}" stroke="{LINE}" stroke-width="2"/>')
        d.text(673, y+8, label, 25, align="middle")
    d.save("02-usecase")


class Activity(Diagram):
    USER = 250
    SYSTEM = 750
    BOX_HEIGHT = 64
    DIAMOND_Y = 19

    def __init__(self, height, title):
        super().__init__(1000, height, title)
        self.rect(12, 12, 976, height - 24, "#fff", 0)
        self.rect(12, 12, 488, 48, "#edf2f2", 0)
        self.rect(500, 12, 488, 48, "#edf2f2", 0)
        self.path([(500, 60), (500, height - 12)])
        self.text(self.USER, 44, "Руководитель", 24, True, "middle")
        self.text(self.SYSTEM, 44, "Система Chronos", 24, True, "middle")

    def action(self, x, y, *lines, width=384):
        self.rect(x - width / 2, y, width, self.BOX_HEIGHT)
        baseline = y + (40 if len(lines) == 1 else 28)
        for index, line in enumerate(lines):
            self.text(x, baseline + index * 24, line, 22, align="middle")

    def initial(self, first_x, first_y):
        self.dot(first_x, 86, 10)
        self.path([(first_x, 97), (first_x, first_y)], True)

    def final(self, x, previous_bottom, y):
        self.path([(x, previous_bottom), (x, y - 14)], True)
        self.dot(x, y, 14, "#fff")
        self.dot(x, y, 7)

    def next_action(self, from_x, from_y, to_x, to_y):
        bottom = from_y + self.BOX_HEIGHT
        mid = (bottom + to_y) / 2
        points = [(from_x, bottom), (to_x, to_y)]
        if from_x != to_x:
            points = [(from_x, bottom), (from_x, mid), (to_x, mid), (to_x, to_y)]
        self.path(points, True)

    def decision(self, x, preceding_y, y):
        self.path([(x, preceding_y + self.BOX_HEIGHT), (x, y - self.DIAMOND_Y)], True)
        self.parts.append(f'<polygon points="{x},{y-19} {x+26},{y} {x},{y+19} {x-26},{y}" fill="#fff" stroke="{LINE}" stroke-width="2.5"/>')

    def guard(self, points, label, label_x, label_y):
        self.path(points, True)
        # A white backing keeps guards readable over the separator between lanes.
        width = len(label) * 10
        self.rect(label_x - width / 2, label_y - 19, width, 23, "#fff", 0, "none")
        self.text(label_x, label_y, "[" + label + "]", 19, True, "middle")


def main_activity():
    d = Activity(755, "Ручная смена исполнителя")
    u, s = d.USER, d.SYSTEM
    d.initial(u, 117)
    d.action(u, 117, "Открыть перегруженный день", "и выбрать задачу")
    d.action(u, 215, "Выбрать исполнителя и открыть", "сводку плана")
    d.action(s, 313, "Проверить срок и права", "Показать загрузку до и после")
    d.action(u, 411, "Сравнить загрузку участников")
    d.next_action(u, 117, u, 215)
    d.next_action(u, 215, s, 313)
    d.next_action(s, 313, u, 411)
    d.decision(u, 411, 527)
    d.guard([(u, 546), (u, 609)], "отмена", 315, 581)
    d.guard([(u + 26, 527), (s, 527), (s, 609)], "сохранить", 606, 514)
    d.action(u, 609, "Вернуться к сводке команды")
    d.action(s, 609, "Сохранить назначение", "и пересчитать загрузку")
    d.final(u, 673, 712)
    d.final(s, 673, 712)
    d.save("03-activity-main")


def recommendation_activity():
    d = Activity(823, "Корректировка плана по рекомендации")
    u, s = d.USER, d.SYSTEM
    d.initial(u, 117)
    d.action(u, 117, "Выбрать задачу и запросить", "вариант изменения")
    d.action(s, 218, "Подобрать вариант и рассчитать", "загрузку участников по дням")
    d.next_action(u, 117, s, 218)
    d.decision(s, 218, 340)
    d.guard([(s - 26, 340), (u, 340), (u, 411)], "вариант выполним", 562, 327)
    d.guard([(s, 359), (s, 411)], "есть нарушение", 859, 390)
    d.action(u, 411, "Сравнить план до и после")
    d.action(s, 411, "Показать причину отказа", "и блокировать сохранение")
    d.final(s, 475, 516)
    d.decision(u, 411, 571)
    d.guard([(u, 590), (u, 659)], "отмена", 313, 626)
    d.guard([(u + 26, 571), (s, 571), (s, 659)], "подтвердить", 605, 558)
    d.action(u, 659, "Вернуться к сводке команды")
    d.action(s, 659, "Проверить актуальность плана", "Сохранить и пересчитать часы")
    d.final(u, 723, 770)
    d.final(s, 723, 770)
    d.save("04-activity-alternative")


def timeout_activity():
    d = Activity(795, "Обработка тайм-аута рекомендации")
    u, s = d.USER, d.SYSTEM
    d.initial(u, 117)
    d.action(u, 117, "Запросить вариант исправления", "перегрузки")
    d.action(s, 219, "Обнаружить тайм-аут запроса", "к сервису ИИ")
    d.action(s, 321, "Показать ошибку и оставить", "текущий план")
    d.action(u, 423, "Выбрать следующее действие")
    d.next_action(u, 117, s, 219)
    d.next_action(s, 219, s, 321)
    d.next_action(s, 321, u, 423)
    d.decision(u, 423, 554)
    d.guard([(u - 26, 554), (131, 554), (131, 648)], "править", 149, 540)
    d.guard([(u + 26, 554), (369, 554), (369, 648)], "закрыть", 354, 540)
    d.action(131, 648, "Открыть задачу", "для ручной правки", width=204)
    d.action(369, 648, "Вернуться к", "сводке команды", width=204)
    d.final(131, 712, 753)
    d.final(369, 712, 753)
    d.save("05-activity-exception")


if __name__ == "__main__":
    structure()
    system_tree()
    use_cases()
    main_activity()
    recommendation_activity()
    timeout_activity()
    draw_er(Diagram, OUT)
    subprocess.run([RUNTIME / "bin/node", ROOT / "render_full_er.mjs"], check=True)
