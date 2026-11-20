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


def activity(name, title, steps, guards, branches):
    """One initial node, one unlabelled decision and two distinct visible outcomes."""
    d = Diagram(1060, 830, title)
    d.dot(530, 20, 11)
    y = 58
    d.path([(530,32),(530,y)], True)
    for i, (who, action) in enumerate(steps):
        d.rect(214,y,632,70)
        d.text(530,y+27,who,17,True,"middle","#38635f")
        d.text(530,y+54,action,24,align="middle")
        if i < len(steps)-1:
            d.path([(530,y+70),(530,y+101)],True)
        y += 101
    decision_y = y-101+70+55
    d.path([(530,decision_y-55),(530,decision_y-17)],True)
    d.parts.append(f'<polygon points="530,{decision_y-17} 554,{decision_y} 530,{decision_y+17} 506,{decision_y}" fill="white" stroke="{LINE}" stroke-width="2.5"/>')
    for x, start, guard, branch in zip([259,801],[506,554],guards,branches):
        top = decision_y+62
        d.path([(start,decision_y),(x,decision_y),(x,top)], True)
        d.text((start+x)/2,decision_y-11,"["+guard+"]",20,True,"middle")
        for i,(who,lines) in enumerate(branch):
            by = top+i*104
            d.rect(x-243,by,486,79, "#f1f6f7" if x==259 else "#f7f7f7")
            d.text(x,by+22,who,16,True,"middle","#38635f")
            for j,line in enumerate(lines):
                d.text(x,by+47+24*j,line,22,align="middle")
            if i < len(branch)-1: d.path([(x,by+79),(x,by+104)],True)
        end = top+(len(branch)-1)*104+79+42
        d.path([(x,end-42),(x,end-13)], True)
        d.dot(x,end,13,"white")
        d.dot(x,end,7)
    d.height = max(decision_y+62+(len(b)-1)*104+79+42+22 for b in branches)
    d.parts[2] = f'<rect width="{d.width}" height="{d.height}" fill="white"/>'
    d.save(name)


if __name__ == "__main__":
    structure()
    use_cases()
    activity("03-activity-main","Основной сценарий корректировки плана",[
        ("Руководитель","Открыть перегруженный день и выбрать задачу"),
        ("Руководитель","Вручную выбрать нового исполнителя"),
        ("Chronos","Проверить срок и показать часы обоих участников"),
        ("Руководитель","Сравнить загрузку и выбрать действие")],
        ["подтвердил","отменил"],[
            [("Chronos",["Сохранить назначение","и пересчитать дневной план"]),("Руководитель",["Открыть сводку и увидеть","обновлённую загрузку"])],
            [("Chronos",["Закрыть черновик и показать","прежнее назначение"])]])
    activity("04-activity-alternative","Альтернативный сценарий с рекомендацией",[
        ("Руководитель","Выбрать задачу и запросить вариант переноса"),
        ("Chronos","Получить предложение и пересчитать затронутые дни"),
        ("Chronos","Сопоставить даты со сроком и часы с доступностью")],
        ["вариант допустим","есть нарушение"],[
            [("Руководитель",["Сравнить часы до и после","и подтвердить вариант"]),("Chronos",["Повторно проверить план, сохранить","и показать новую загрузку"])],
            [("Chronos",["Показать проблемный день и причину,","заблокировать подтверждение"]),("Руководитель",["Вернуться к выбору варианта","или открыть задачу для ручной правки"])]])
    activity("05-activity-exception","Исключительный сценарий при отказе ИИ",[
        ("Руководитель","Запросить варианты для перегруженного дня"),
        ("Chronos","Завершить ожидание ответа по тайм-ауту"),
        ("Chronos","Показать сообщение и предложить ручную правку")],
        ["выбрана ручная правка","выбран выход"],[
            [("Руководитель",["Изменить план вручную, посмотреть","расчёт и подтвердить изменение"]),("Chronos",["Сохранить ручной план и обновить","загрузку участников"])],
            [("Chronos",["Вернуть руководителя к сводке","с прежним планом"])]])
    draw_er(Diagram, OUT)
    subprocess.run([RUNTIME / "bin/node", ROOT / "render_full_er.mjs"], check=True)
