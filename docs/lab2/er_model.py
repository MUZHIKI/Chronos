"""Domain entities and their relationships, shared by the four ER sheets and DOT."""
from html import escape

# Tags are visible on both SVG and DOT. Multiple PK rows form one composite key.
ENTITIES = {
    "users": ("Пользователь", ["PK id", "email", "password_hash", "name"]),
    "teams": ("Команда", ["PK id", "name", "timezone", "plan_revision"]),
    "memberships": ("Участник команды", ["PK id", "FK user_id", "FK team_id", "active"]),
    "roles": ("Роль", ["PK code", "name"]),
    "membership_roles": ("Роль участника", ["PK/FK member_id", "PK/FK role_code"]),
    "invitations": ("Приглашение", ["PK id", "FK team_id", "email", "token_hash", "expires_at", "accepted_at"]),
    "invitation_roles": ("Роль приглашения", ["PK/FK invitation_id", "PK/FK role_code"]),
    "weekly_intervals": ("Рабочий интервал", ["PK id", "FK member_id", "weekday", "start_minute", "end_minute"]),
    "date_changes": ("Изменение на дату", ["PK id", "FK member_id", "FK task_id", "date, kind", "full_day", "start_minute", "end_minute"]),
    "tasks": ("Задача", ["PK id", "FK team_id", "FK assignee_id", "FK priority_code", "FK status_code", "title, description", "estimate_minutes", "due_date"]),
    "priority_levels": ("Уровень приоритета", ["PK code", "name", "sort_order"]),
    "task_statuses": ("Статус задачи", ["PK code", "name"]),
    "task_days": ("Дневной план задачи", ["PK/FK task_id", "PK date", "planned_minutes"]),
    "timers": ("Таймер", ["PK id", "FK member_id", "FK task_id", "started_at", "stopped_at"]),
    "time_entries": ("Запись времени", ["PK id", "FK author_id", "FK task_id", "FK timer_id", "start_at", "end_at", "source"]),
    "plan_proposals": ("Предложение по плану", ["PK id", "FK requester_id", "FK task_id", "kind, status", "patch, explanation", "base_revision", "expires_at"]),
    "notifications": ("Уведомление", ["PK id", "FK recipient_id", "type, payload", "dedup_key", "created_at", "read_at"]),
}

W, ROW, HEADER = 304, 27, 64
EDGE_CARDINALITIES = {
    ("time_entries", "timer_id"): ("optional", "optional"),
    ("date_changes", "task_id"): ("optional", "many"),
}
SHEETS = [
    ("06-er-people", "Участники и роли", 807, [
        ("users", 16, 67, False), ("memberships", 399, 67, False), ("membership_roles", 781, 67, False),
        ("roles", 781, 320, False), ("teams", 16, 541, False), ("invitations", 399, 541, False),
        ("invitation_roles", 781, 541, False)], [
        ("users", "memberships", "user_id", "E", "W", 148, 175, [(359,148),(359,175)]),
        ("memberships", "membership_roles", "member_id", "E", "W", 148, 148, []),
        ("teams", "memberships", "team_id", "N", "S", 167, 549, [(167,382),(549,382)]),
        ("teams", "invitations", "team_id", "E", "W", 622, 649, [(359,622),(359,649)]),
        ("invitations", "invitation_roles", "invitation_id", "E", "W", 622, 622, []),
        ("roles", "membership_roles", "role_code", "N", "S", 935, 935, []),
        ("roles", "invitation_roles", "role_code", "S", "N", 935, 935, []),
    ]),
    ("07-er-work", "График и план задач", 939, [
        ("weekly_intervals",16,65,False),("memberships",399,65,True),("date_changes",781,65,False),
        ("teams",16,403,True),("tasks",399,347,False),("priority_levels",781,364,False),
        ("task_statuses",781,555,False),("task_days",399,743,False)], [
        ("memberships","weekly_intervals","member_id","W","E",146,173,[(359,146),(359,173)]),
        ("memberships","date_changes","member_id","E","W",146,173,[(742,146),(742,173)]),
        ("memberships","tasks","assignee_id","S","N",550,550,[]),
        ("tasks","date_changes","task_id","N","W",650,200,[(650,278),(743,278),(743,200)]),
        ("teams","tasks","team_id","E","W",484,455,[(359,484),(359,455)]),
        ("task_statuses","tasks","status_code","W","E",636,536,[(742,636),(742,536)]),
        ("priority_levels","tasks","priority_code","W","E",445,509,[(742,445),(742,509)]),
        ("tasks","task_days","task_id","S","N",550,550,[]),
    ]),
    ("09-er-time","Таймер и записи времени",750,[
        ("memberships",16,314,True),("tasks",781,314,True),("timers",399,62,False),
        ("time_entries",399,460,False)],[
        ("memberships","timers","member_id","N","W",168,170,[(168,170)]),
        ("tasks","timers","task_id","N","E",934,197,[(934,197)]),
        ("memberships","time_entries","author_id","S","W",168,568,[(168,568)]),
        ("tasks","time_entries","task_id","S","E",934,595,[(934,595)]),
        ("timers","time_entries","timer_id","S","N",550,550,[]),
    ]),
    ("10-er-planning","Предложения и уведомления",707,[
        ("memberships",16,79,True),("tasks",781,79,True),("plan_proposals",565,365,False),
        ("notifications",63,365,False)],[
        ("memberships","notifications","recipient_id","S","N",165,165,[]),
        ("memberships","plan_proposals","requester_id","E","N",150,637,[(637,150)]),
        ("tasks","plan_proposals","task_id","S","N",930,795,[(930,266),(795,266)]),
    ]),
]


def marker(d, x, y, side, cardinality):
    dx,dy = {"W":(-1,0),"E":(1,0),"N":(0,-1),"S":(0,1)}[side]
    def point(along, across=0):
        return (x+along*dx-across*dy, y+along*dy+across*dx)
    if cardinality == "many":
        d.path([point(1,8),point(15),point(1,-8)])
    else:
        d.path([point(8,-8),point(8,8)])
    if cardinality == "one":
        d.path([point(15,-8),point(15,8)])
    else:
        d.dot(*point(22),4.8,"white","#445d70")


def draw_er(Diagram, out):
    relations = []
    for filename,title,height,nodes,edges in SHEETS:
        d = Diagram(1100,height,title)
        d.text(16,34,title,27,True)
        positions = {}
        for key,x,y,ref in nodes:
            label,attrs = ENTITIES[key]
            rows = ["PK " + ("code" if attrs[0]=="PK code" else "id")] if ref else attrs
            h = HEADER + ROW*len(rows)+10
            positions[key] = (x,y,h)
            d.parts.append(f'<g data-entity="{key}" data-reference="{str(ref).lower()}">')
            d.rect(x,y,W,h,"#ffffff",4)
            d.rect(x,y,W,HEADER,"#edf2f2" if ref else "#dce9e9",4)
            d.text(x+12,y+28,label,23,True)
            d.text(x+13,y+52,key+(" · ссылка" if ref else ""),18)
            for i,row in enumerate(rows):
                tag,space,value = row.partition(" ")
                if tag not in ["PK","FK","PK/FK"]:
                    tag,value = "",row
                ty=y+HEADER+24+i*ROW
                if tag: d.text(x+12,ty,tag,16,True,color="#30655e")
                d.text(x+74,ty,value,22)
            d.parts.append("</g>")

        def port(key, side, offset):
            x,y,h=positions[key]
            if side in ["E","W"]:
                assert y+5 <= offset <= y+h-5, (key,side,offset)
                return (x+W if side=="E" else x,offset)
            assert x+5 <= offset <= x+W-5, (key,side,offset)
            return (offset,y+h if side=="S" else y)

        for parent,child,fk,a,b,offset_a,offset_b,bends in edges:
            start,end=port(parent,a,offset_a),port(child,b,offset_b)
            parent_count,child_count=EDGE_CARDINALITIES.get((child,fk),("one","many"))
            relations.append((parent,child,fk,parent_count,child_count))
            d.parts.append(f'<g data-parent="{parent}" data-child="{child}" data-fk="{fk}"><title>{escape(child+"."+fk+" → "+parent)}</title>')
            d.path([start,*bends,end])
            marker(d,*start,a,parent_count)
            marker(d,*end,b,child_count)
            d.parts.append("</g>")
        d.save(filename)

    declared = {(key,row.split()[1]) for key,(_,rows) in ENTITIES.items() for row in rows if "FK " in row}
    drawn = [(c,f) for _,c,f,_,_ in relations]
    assert set(drawn)==declared and len(drawn)==len(declared), "Each FK needs one drawn relationship"
    lines=['digraph Chronos {','graph [rankdir=LR, nodesep=0.7, ranksep=1.3, splines=polyline];',
           'node [shape=record, fontname="Arial", fontsize=14];','edge [dir=both, fontsize=11, fontname="Arial"];']
    for key,(title,rows) in ENTITIES.items():
        attributes="\\l".join(rows)+"\\l"
        lines.append(f'{key} [label="{{{title} / {key}|{attributes}}}"];')
    arrow = {"one": "teetee", "optional": "odottee", "many": "crowodot"}
    for p,c,f,parent_count,child_count in relations:
        tail,head=arrow[parent_count],arrow[child_count]
        lines.append(f'{p} -> {c} [arrowtail="{tail}", arrowhead="{head}", label="{f}"];')
    (out/"08-er-full.dot").write_text("\n".join(lines+["}",""]),encoding="utf-8")
