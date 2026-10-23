from pathlib import Path
from docx import Document
from docx.shared import Inches,Pt,RGBColor
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.enum.table import WD_TABLE_ALIGNMENT,WD_CELL_VERTICAL_ALIGNMENT
from docx.opc.constants import RELATIONSHIP_TYPE as RT
from PIL import Image
from architecture_content import PAGES

ROOT=Path(__file__).resolve().parent
doc=Document();sec=doc.sections[0]
sec.page_width=Inches(8.5);sec.page_height=Inches(11)
sec.top_margin=sec.bottom_margin=Inches(.62);sec.left_margin=sec.right_margin=Inches(.7)
for name in ['Normal','Title','Subtitle','Heading 1','Heading 2']:
 st=doc.styles[name];st.font.name='Arial';st.font.color.rgb=RGBColor(0,0,0);st.font.size=Pt(11 if name=='Normal' else 20 if name in ['Title','Heading 1'] else 12)
 st.paragraph_format.space_after=Pt(7)
 if st.element.pPr is not None:
  for e in list(st.element.pPr.findall(qn('w:pBdr'))):st.element.pPr.remove(e)
doc.styles['Normal'].paragraph_format.line_spacing=1.08
def link(text,url):
 p=doc.add_paragraph();el=OxmlElement('w:hyperlink');el.set(qn('r:id'),p.part.relate_to(url,RT.HYPERLINK,is_external=True));r=OxmlElement('w:r');pr=OxmlElement('w:rPr');col=OxmlElement('w:color');col.set(qn('w:val'),'086F69');pr.append(col);r.append(pr);t=OxmlElement('w:t');t.text=text;r.append(t);el.append(r);p._p.append(el)
def table(headers,rows):
 t=doc.add_table(rows=1,cols=len(headers));t.autofit=False;t.alignment=WD_TABLE_ALIGNMENT.CENTER
 widths=[2.65,4.45] if len(headers)==2 else [7.1/len(headers)]*len(headers)
 for col,w in zip(t.columns,widths):col.width=Inches(w)
 for i,row in enumerate([headers]+rows):
  cells=t.rows[0].cells if i==0 else t.add_row().cells
  for j,(c,text) in enumerate(zip(cells,row)):
   c.width=Inches(widths[j]);c.vertical_alignment=WD_CELL_VERTICAL_ALIGNMENT.CENTER;c.text=text
   pr=c._tc.get_or_add_tcPr();sh=OxmlElement('w:shd');sh.set(qn('w:fill'),'E4ECEF' if i==0 else 'F7F9FA' if i%2==0 else 'FFFFFF');pr.append(sh)
   borders=OxmlElement('w:tcBorders')
   for edge in ['top','left','bottom','right']:
    e=OxmlElement('w:'+edge);e.set(qn('w:val'),'single');e.set(qn('w:sz'),'4');e.set(qn('w:color'),'D9D9D9');borders.append(e)
   pr.append(borders);m=OxmlElement('w:tcMar')
   for edge in ['top','left','bottom','right']:
    e=OxmlElement('w:'+edge);e.set(qn('w:w'),'85');e.set(qn('w:type'),'dxa');m.append(e)
   pr.append(m)
   for p in c.paragraphs:
    p.paragraph_format.space_after=Pt(1);p.paragraph_format.line_spacing=1.02
    for run in p.runs:run.font.size=Pt(10);run.bold=i==0
  rowpr=t.rows[i]._tr.get_or_add_trPr();cant=OxmlElement('w:cantSplit');rowpr.append(cant)
  if i==0:repeat=OxmlElement('w:tblHeader');rowpr.append(repeat)
 doc.add_paragraph().paragraph_format.space_after=Pt(1)
md=[]
for i,(title,blocks) in enumerate(PAGES):
 if i:doc.add_page_break()
 doc.add_paragraph(title,style='Title' if i==0 else 'Heading 1');md.extend(['# '+title,''])
 for kind,value in blocks:
  if kind=='p':doc.add_paragraph(value);md.extend([value,''])
  elif kind=='h2':doc.add_paragraph(value,style='Heading 2');md.extend(['## '+value,''])
  elif kind=='image':
   path=Path('/private/tmp/chronos-lab2/diagrams')/(value+'.png');im=Image.open(path);w,h=im.size;width=min(7.1,7.0*w/h)
   shape=doc.add_picture(str(path),width=Inches(width));shape._inline.docPr.set('descr',title)
   md.extend([f'![{title}](diagrams/{value}.svg)',''])
  elif kind=='code':
   p=doc.add_paragraph();r=p.add_run(value);r.font.name='Courier New';r.font.size=Pt(9);p.paragraph_format.line_spacing=1.0
   md.extend(['```',value,'```',''])
  elif kind=='table':
   headers,rows=value;table(headers,rows);md.append('| '+' | '.join(headers)+' |');md.append('| '+' | '.join(['---']*len(headers))+' |');md.extend('| '+' | '.join(r)+' |' for r in rows);md.append('')
  elif kind=='link':link(*value);md.extend([f'[{value[0]}]({value[1]})',''])
foot=sec.footer.paragraphs[0];foot.alignment=WD_ALIGN_PARAGRAPH.RIGHT
f=OxmlElement('w:fldSimple');f.set(qn('w:instr'),'PAGE');foot._p.append(f)
doc.core_properties.title='Архитектура и прототип Chronos Лабораторная работа 2'
doc.core_properties.author='Эльмир Нуруллин; Владимир Душкин'
doc.save(ROOT/'Chronos_ЛР2_архитектура.docx')
(ROOT/'architecture.md').write_text('\n'.join(md),encoding='utf-8')
print(f'Built {len(PAGES)} document sections')
