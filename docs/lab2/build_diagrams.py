"""Editable SVG architecture and UML/ER diagrams for Chronos."""
from pathlib import Path
from html import escape
import subprocess

ROOT=Path(__file__).resolve().parent
OUT=ROOT/'diagrams';OUT.mkdir(exist_ok=True)
PNG=Path('/private/tmp/chronos-lab2/diagrams');PNG.mkdir(parents=True,exist_ok=True)
class Diagram:
 def __init__(self,w,h,title):
  self.w=w;self.h=h;self.s=[f'<svg xmlns="http://www.w3.org/2000/svg" width="{w}" height="{h}" viewBox="0 0 {w} {h}"><defs><marker id="a" markerWidth="10" markerHeight="8" refX="9" refY="4" orient="auto"><path d="M0 0 L10 4 L0 8 Z" fill="#42576a"/></marker></defs><rect width="100%" height="100%" fill="white"/>'];self.text(25,36,title,24,True)
 def text(self,x,y,t,size=20,bold=False):self.s.append(f'<text x="{x}" y="{y}" font-family="Arial,sans-serif" font-size="{size}" font-weight="{"bold" if bold else "normal"}" fill="#172b40">{escape(t)}</text>')
 def box(self,x,y,w,h,title,lines=(),fill='#f2f7f7'):
  self.s.append(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="10" fill="{fill}" stroke="#42576a" stroke-width="2"/>');self.text(x+16,y+31,title,21,True)
  for i,l in enumerate(lines):self.text(x+16,y+64+i*27,l,19)
 def path(self,points,label='',x=None,y=None,arrow=True):
  self.s.append(f'<polyline points="{" ".join(f"{a},{b}" for a,b in points)}" fill="none" stroke="#42576a" stroke-width="2"'+(' marker-end="url(#a)"' if arrow else '')+'/>')
  if label:self.text(x or points[0][0]+8,y or (points[0][1]+points[-1][1])/2,label,18)
 def circle(self,x,y,r=10,final=False):
  if final:self.s.append(f'<circle cx="{x}" cy="{y}" r="15" fill="white" stroke="#172b40" stroke-width="2"/>')
  self.s.append(f'<circle cx="{x}" cy="{y}" r="{r}" fill="#172b40"/>')
 def diamond(self,x,y,label):
  self.s.append(f'<polygon points="{x},{y-40} {x+100},{y} {x},{y+40} {x-100},{y}" fill="#fff8e4" stroke="#42576a" stroke-width="2"/>');self.text(x-80,y+7,label,18)
 def save(self,name):
  p=OUT/(name+'.svg');p.write_text('\n'.join(self.s+['</svg>']),encoding='utf-8')
  subprocess.run(['/Users/vladimir/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/bin/node','-e','const s=require("/Users/vladimir/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/sharp");s(process.argv[1],{density:144}).png().toFile(process.argv[2]).catch(e=>{console.error(e);process.exit(1)});',str(p),str(PNG/(name+'.png'))],check=True)

d=Diagram(1080,880,'Структурная схема проектируемой системы')
d.box(260,70,560,115,'Vue 3 в браузере',['Экраны, навигация, формы, адаптация', 'API client; отображение часов и состояний'])
d.path([(540,185),(540,235)],'HTTPS JSON',550,215)
d.box(100,235,880,105,'Laravel HTTP API',['Сессия, CSRF, Form Request, Policy, DTO; ответы и ошибки'])
d.path([(540,340),(540,360),(310,360),(310,380)])
d.box(90,380,440,150,'Прикладные сервисы',['Графики и изменения на дату','Задачи, план, таймер, сводки','Транзакция и проверка версии'])
d.box(560,380,440,150,'Расчёт и помощь ИИ',['CapacityCalculator — точные часы','PlanValidator — сроки и дефицит','AiGateway — только предложения'])
d.path([(530,450),(560,450)])
d.box(100,630,550,135,'PostgreSQL',['Eloquent и миграции; PK, FK, CHECK', 'План, графики, время, версии', 'Журнал рекомендаций; резервные копии'])
d.path([(310,530),(310,630)],'Eloquent',325,586)
d.box(740,630,280,135,'Внешний ИИ',['Минимальный контекст','Тайм-аут до 30 с','Без доступа к БД'])
d.path([(840,530),(840,630)],'AiGateway',855,585)
d.text(105,830,'ИИ → предложение → детерминированная проверка → подтверждение → транзакция',21,True)
d.save('01-structure')

d=Diagram(1080,1120,'UML варианты использования Chronos')
d.s.append('<rect x="200" y="65" width="680" height="1000" rx="5" fill="none" stroke="#42576a" stroke-width="2"/>');d.text(475,95,'Chronos',23,True)
def actor(x,y,name):
 d.s.append(f'<circle cx="{x}" cy="{y}" r="16" fill="white" stroke="#42576a" stroke-width="2"/><path d="M{x} {y+16} V{y+65} M{x-29} {y+38} H{x+29} M{x} {y+65} L{x-27} {y+100} M{x} {y+65} L{x+27} {y+100}" fill="none" stroke="#42576a" stroke-width="2"/>');d.text(x-75,y+133,name,19)
actor(95,260,'Сотрудник');actor(95,730,'Руководитель');actor(985,180,'Администратор')
cases=[('Войти по email и паролю',145),('Изменить личный график и дату',245),('Планировать свои задачи',345),('Вести таймер и записи времени',445),('Видеть свой план и факт',545),('Получить диапазон оценки ИИ',645),('Планировать команду и перегрузку',765),('Проверить и подтвердить вариант ИИ',875),('Пригласить и назначить роли',995)]
for text,y in cases:
 d.s.append(f'<ellipse cx="540" cy="{y}" rx="300" ry="35" fill="#f2f7f7" stroke="#42576a" stroke-width="2"/>');d.text(270,y+7,text,20)
for y in [145,245,345,445,545,645]:d.path([(125,310),(175,310),(175,y),(240,y)],arrow=False)
for y in [765,875]:d.path([(125,780),(180,780),(180,y),(240,y)],arrow=False)
d.path([(965,230),(910,230),(910,145),(840,145)],arrow=False)
d.path([(965,230),(930,230),(930,995),(840,995)],arrow=False)
d.box(910,570,145,145,'Внешний ИИ',['«system»'],fill='#fff8e4')
for y in [645,875]:d.path([(910,660),(890,660),(890,y),(840,y)],arrow=False)
d.text(235,1097,'Руководитель также использует личные функции сотрудника; администратор — отдельно.',17)
d.save('02-usecase')

def activity(name,title,steps,decision,yes,no):
 d=Diagram(1080,1100,title);d.circle(420,78);y=115
 for title,lines in steps:
  d.path([(420,y-27),(420,y)]);d.box(150,y,540,89,title,lines);y+=125
 d.path([(420,y-36),(420,y-10)]);d.diamond(420,y+30,decision)
 d.path([(420,y+70),(420,y+130)],'[да]',435,y+104)
 d.box(150,y+130,540,94,yes[0],[yes[1]])
 d.path([(420,y+224),(420,y+265)]);d.circle(420,y+280,final=True)
 d.path([(520,y+30),(805,y+30),(805,y-80)],'[нет]',710,y+10)
 d.box(710,y-175,325,95,no[0],[no[1]],fill='#fff2e9')
 d.path([(870,y-80),(960,y-80),(960,y+275),(450,y+275)])
 d.text(715,1040,'Ветка «нет» не меняет данные.',18)
 d.save(name)
activity('03-activity-main','UML activity основной сценарий',[
 ('Сотрудник задаёт описание задачи',['После входа; личный график уже задан']),
 ('ИИ возвращает диапазон и пояснение',['Пользователь выбирает или правит оценку']),
 ('Сотрудник распределяет часы по датам',['Система показывает долю и общую загрузку']),
 ('Система проверяет план и права',['Сумма = оценке; даты не позже срока'])],
 'План корректен?',('Подтверждение и сохранение','Пересчитать дни, неделю, цвета; открыть план'),('Показать ошибки','Вернуть карточку на правку'))
activity('04-activity-alternative','UML activity альтернативный сценарий',[
 ('Сотрудник открывает изменения на дату',['Выбирает среду 21 октября 2026']),
 ('Добавляет разовые часы 09:00–12:00',['Недельный шаблон не меняется']),
 ('Система проверяет интервалы и права',['Шаг 15 минут; пересечений рабочих часов нет']),
 ('Показать предпросмотр недели',['16 → 19 ч; дефицит 4 → 1 ч'])],
 'Подтверждено?',('Сохранить только на эту дату','Пересчитать дни; следующая неделя прежняя'),('Отмена изменения','Вернуть сохранённый график'))
activity('05-activity-exception','UML activity исключительный сценарий',[
 ('Руководитель запрашивает помощь ИИ',['Передать доступный контекст без email и паролей']),
 ('AiGateway завершает запрос ошибкой',['Истёк тайм-аут; план не изменяется']),
 ('Показать ошибку и ручной режим',['Открыть задачу для переноса или смены исполнителя']),
 ('Проверить ручной план и показать часы',['Срок, сумма часов, права; предупредить о дефиците'])],
 'Подтверждено?',('Сохранить корректный ручной план','В транзакции; пересчитать затронутые дни'),('Отмена или ошибка','Оставить исходные данные'))

entities={
 'teams':['PK id uuid','name text','timezone text','plan_revision bigint'],
 'users':['PK id uuid','email text UNIQUE','password_hash text','name text'],
 'memberships':['PK id uuid','FK team_id → teams','FK user_id → users','roles text[]','active boolean'],
 'weekly_intervals':['PK id uuid','FK member_id → memberships','weekday smallint','start_minute smallint','end_minute smallint'],
 'date_changes':['PK id uuid','FK member_id → memberships','date date; kind text','full_day boolean','start_minute / end_minute'],
 'tasks':['PK id uuid','FK team_id → teams','FK assignee_id → memberships','title, description text','estimate_minutes integer','due_date date','priority, status text'],
 'task_days':['PK FK task_id → tasks','PK date date','planned_minutes integer'],
 'time_entries':['PK id uuid','FK task_id → tasks','FK author_id → memberships','FK timer_id → timers NULL UNIQUE','start_at, end_at timestamptz','source text'],
 'timers':['PK id uuid','FK member_id → memberships','FK task_id → tasks','started_at timestamptz','stopped_at timestamptz NULL'],
 'ai_proposals':['PK id uuid','FK requester_id → memberships','FK task_id → tasks','kind, status text','payload jsonb; explanation text','base_revision bigint','expires_at timestamptz'],
 'invitations':['PK id uuid','FK team_id → teams','email text; roles text[]','token_hash text UNIQUE','expires_at, accepted_at timestamptz'],
 'notifications':['PK id uuid','FK recipient_id → memberships','dedup_key text UNIQUE','type text; payload jsonb','created_at, read_at timestamptz'],
}
def er(name,title,left,right,relations,footnote):
 d=Diagram(1080,1160,title);pos={}
 for col,items in enumerate([left,right]):
  for i,key in enumerate(items):
   x=25+col*565;y=75+i*330;h=68+len(entities[key])*28
   d.box(x,y,490,h,key,entities[key]);pos[key]=(x,y,h)
 for i,(a,b,label) in enumerate(relations):
  ax,ay,ah=pos[a];bx,by,bh=pos[b]
  if ax<bx:
   xx=535+i*5;pts=[(ax+490,ay+ah-22),(xx,ay+ah-22),(xx,by+bh-22),(bx,by+bh-22)]
  else:
   xx=ax+490-15-i*4;pts=[(ax+490,ay+ah-22),(xx+20,ay+ah-22),(xx+20,by+bh-22),(bx+490,by+bh-22)]
  d.path(pts,arrow=False)
  d.text(ax+380,ay+ah-30,'1',18,True);d.text(bx+435,by+bh-4,'0..*',18,True)
 d.text(25,1115,footnote,18)
 d.save(name)
er('06-er-people','ER модель участники и доступность',
 ['users','teams','memberships'],['weekly_intervals','date_changes','invitations'],
 [('memberships','weekly_intervals',''),('memberships','date_changes',''),('teams','invitations','')],
 'memberships → users и teams: много к одному; UNIQUE(team_id, user_id).')
er('07-er-work','ER модель задачи и учёт времени',
 ['tasks','time_entries','ai_proposals'],['task_days','timers','notifications'],
 [('tasks','task_days',''),('tasks','timers','')],
 'Остальные FK направлены к сущностям первого листа; полная кратность приведена в документе.')
relations=[('teams','memberships','team_id'),('users','memberships','user_id'),('memberships','weekly_intervals','member_id'),('memberships','date_changes','member_id'),('teams','tasks','team_id'),('memberships','tasks','assignee_id'),('tasks','task_days','task_id'),('tasks','time_entries','task_id'),('memberships','time_entries','author_id'),('timers','time_entries','timer_id · 0..1 : 0..1'),('memberships','timers','member_id'),('tasks','timers','task_id'),('tasks','ai_proposals','task_id'),('memberships','ai_proposals','requester_id'),('teams','invitations','team_id'),('memberships','notifications','recipient_id')]
dot=['digraph Chronos {','graph [rankdir=LR, bgcolor="white", nodesep=.55, ranksep=1.4, splines=polyline];','node [shape=record,fontname="Arial",fontsize=18,style=filled,fillcolor="#f2f7f7",color="#42576a",margin=".16,.12"];','edge [fontname="Arial",fontsize=13,color="#42576a",arrowhead=none];']
for name,attrs in entities.items():
 label='{'+name+'|'+'\\l'.join(a.replace('→','to').replace('[]',' array') for a in attrs)+'\\l}'
 dot.append(f'{name} [label="{label}"];')
for parent,child,key in relations:
 tail,head=('0..1','0..1') if parent=='timers' and child=='time_entries' else ('1','0..*')
 dot.append(f'{parent} -> {child} [label="{key}",taillabel="{tail}",headlabel="{head}",labeldistance=2];')
dot.append('}')
(OUT/'08-er-full.dot').write_text('\n'.join(dot),encoding='utf-8')
print('Created 7 editable SVG diagrams')
