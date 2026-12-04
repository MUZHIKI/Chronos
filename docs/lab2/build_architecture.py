"""Render the same report outline, figures and tables to Word and Markdown."""
from io import BytesIO
from pathlib import Path
import subprocess
from tempfile import gettempdir
from urllib.parse import quote

from docx import Document
from docx.enum.style import WD_STYLE_TYPE
from docx.enum.table import WD_TABLE_ALIGNMENT, WD_CELL_VERTICAL_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Inches, Pt, RGBColor
from docx.opc.constants import RELATIONSHIP_TYPE as RT
from docx.opc.packuri import PackURI
from docx.opc.part import Part
from lxml import etree
from PIL import Image

from architecture_content import PAGES

ROOT = Path(__file__).resolve().parent
PNG = Path(gettempdir())/"chronos-lab2"/"diagrams"
NODE = Path.home()/".cache/codex-runtimes/codex-primary-runtime/dependencies/node"
SVG_NAMESPACE = "http://schemas.microsoft.com/office/drawing/2016/SVG/main"
doc = Document()
sec = doc.sections[0]
sec.page_width, sec.page_height = Inches(8.5), Inches(11)
sec.top_margin, sec.bottom_margin = Inches(.62), Inches(.62)
sec.left_margin = sec.right_margin = Inches(.7)
sec.footer_distance = Inches(.30)
styles = doc.styles
for name, size in [("Normal",11),("Title",22),("Heading 1",19),("Heading 2",16),("Heading 3",12)]:
    st=styles[name]
    st.font.name="Arial"
    st.font.size=Pt(size)
    st.font.color.rgb=RGBColor(0,0,0)
    st.paragraph_format.space_before=Pt(7 if name.startswith("Heading") else 0)
    st.paragraph_format.space_after=Pt(6)
    st.paragraph_format.line_spacing=1.06
    if st.element.pPr is not None:
        for e in st.element.pPr.findall(qn("w:pBdr")): st.element.pPr.remove(e)
appendix = styles.add_style("Приложение", WD_STYLE_TYPE.PARAGRAPH)
appendix.base_style=styles["Heading 1"]
caption=styles["Caption"]
caption.font.name="Arial"
caption.font.size=Pt(10)
caption.font.italic=False
caption.font.color.rgb=RGBColor.from_string("324655")
caption.paragraph_format.space_before=Pt(5)
caption.paragraph_format.space_after=Pt(8)


def add_link(label, url):
    p=doc.add_paragraph()
    p.paragraph_format.space_after=Pt(4)
    h=OxmlElement("w:hyperlink")
    target=url if url.startswith("https://") else quote(url,safe="/.-_")
    h.set(qn("r:id"),p.part.relate_to(target, RT.HYPERLINK, is_external=True))
    run=OxmlElement("w:r")
    props=OxmlElement("w:rPr")
    for tag,val in [("color","155e60"),("u","single")]:
        elem=OxmlElement("w:"+tag)
        elem.set(qn("w:val"),val)
        props.append(elem)
    run.append(props)
    tx=OxmlElement("w:t")
    tx.text=label
    run.append(tx)
    h.append(run)
    p._p.append(h)


def add_table(headers, rows, widths):
    t=doc.add_table(rows=0,cols=len(headers))
    t.alignment=WD_TABLE_ALIGNMENT.CENTER
    t.autofit=False
    for col,w in zip(t.columns,widths): col.width=Inches(w)
    borders=OxmlElement("w:tblBorders")
    for edge in ["top","bottom","insideH"]:
        line=OxmlElement("w:"+edge)
        for k,v in [("val","single"),("sz","5"),("color","cbd5d8")]: line.set(qn("w:"+k),v)
        borders.append(line)
    t._tbl.tblPr.append(borders)
    margins=OxmlElement("w:tblCellMar")
    for side,twips in [("top",62),("bottom",62),("left",82),("right",82)]:
        e=OxmlElement("w:"+side)
        e.set(qn("w:w"),str(twips))
        e.set(qn("w:type"),"dxa")
        margins.append(e)
    t._tbl.tblPr.append(margins)
    for i,line in enumerate([headers,*rows]):
        row=t.add_row()
        row._tr.get_or_add_trPr().append(OxmlElement("w:cantSplit"))
        if i==0: row._tr.get_or_add_trPr().append(OxmlElement("w:tblHeader"))
        for j,(cell,value) in enumerate(zip(row.cells,line)):
            cell.width=Inches(widths[j])
            cell.vertical_alignment=WD_CELL_VERTICAL_ALIGNMENT.CENTER
            if i==0 or i%2==0:
                shade=OxmlElement("w:shd")
                shade.set(qn("w:fill"),"e3eeee" if i==0 else "f5f8f8")
                cell._tc.get_or_add_tcPr().append(shade)
            p=cell.paragraphs[0]
            p.paragraph_format.space_after=Pt(0)
            p.paragraph_format.line_spacing=1.0
            r=p.add_run(value)
            r.font.size=Pt(10)
            r.bold=i==0
    # Word otherwise merges consecutive native tables.
    p=doc.add_paragraph()
    p.paragraph_format.line_spacing=Pt(3)
    p.paragraph_format.space_after=Pt(1)


def add_figure(name, label, folder):
    svg_path=ROOT/folder/(name+".svg")
    if folder=="wireframes":
        rasterizer = """
const sharp = require(process.argv[1]);
sharp(process.argv[2], { density: 144 }).png().toBuffer()
    .then(image => process.stdout.write(image))
    .catch(error => { console.error(error); process.exitCode = 1; });
"""
        raster = subprocess.run(
            [NODE/"bin/node", "-e", rasterizer, NODE/"node_modules/sharp", svg_path],
            stdout=subprocess.PIPE,
            check=True,
        ).stdout
    else:
        raster=(PNG/(name+".png")).read_bytes()
    with Image.open(BytesIO(raster)) as im:
        width=min(7.10,6.20*im.width/im.height)
    p=doc.add_paragraph()
    p.alignment=WD_ALIGN_PARAGRAPH.CENTER
    p.paragraph_format.space_after=Pt(0)
    p.paragraph_format.keep_with_next=True
    inline=p.add_run().add_picture(BytesIO(raster),width=Inches(width))._inline
    inline.docPr.set("descr",label)
    # Word uses the editable-source SVG at any zoom. Older viewers can use the PNG.
    svg=Part(PackURI("/word/media/"+name+".svg"),"image/svg+xml",svg_path.read_bytes(),doc.part.package)
    rid=doc.part.relate_to(svg,RT.IMAGE)
    extlist=OxmlElement("a:extLst")
    ext=OxmlElement("a:ext")
    ext.set("uri","{96DAC541-7B7A-43D3-8B79-37D633B846F1}")
    ref=etree.SubElement(ext,"{"+SVG_NAMESPACE+"}svgBlip",nsmap={"asvg":SVG_NAMESPACE})
    ref.set(qn("r:embed"),rid)
    extlist.append(ext)
    inline.xpath(".//a:blip")[0].append(extlist)
    if folder=="diagrams":
        doc.add_paragraph(label,"Caption")


md=[]
headings={"title":("Title","#"),"h1":("Heading 1","##"),"h2":("Heading 2","###"),"h3":("Heading 3","####"),"appendix":("Приложение","##")}
for page_index,blocks in enumerate(PAGES):
    for block_index,(kind,value) in enumerate(blocks):
        if kind in headings:
            style,level=headings[kind]
            p=doc.add_paragraph(value,style)
            if page_index and block_index==0: p.paragraph_format.page_break_before=True
            md.extend([level+" "+value,""])
        elif kind=="p":
            doc.add_paragraph(value)
            md.extend([value,""])
        elif kind=="status":
            p=doc.add_paragraph()
            p.add_run("Статус").bold=True
            p.add_run(" — "+value)
            md.extend(["**Статус** — "+value,""])
        elif kind in ("figure","wireframe"):
            name,label=value
            folder="diagrams" if kind=="figure" else "wireframes"
            add_figure(name,label,folder)
            md.extend([f"![{label}]({folder}/{name}.svg)",""])
            if kind=="figure":
                md.extend([label,""])
        elif kind=="code":
            p=doc.add_paragraph()
            p.paragraph_format.left_indent=Inches(.18)
            p.paragraph_format.line_spacing=1.0
            run=p.add_run(value)
            run.font.name="Courier New"
            run.font.size=Pt(9.5)
            md.extend(["```json",value,"```",""])
        elif kind=="table":
            headers,rows,widths=value
            add_table(headers,rows,widths)
            md.append("| "+" | ".join(headers)+" |")
            md.append("| "+" | ".join(["---"]*len(headers))+" |")
            md.extend("| "+" | ".join(v.replace("|","\\|") for v in row)+" |" for row in rows)
            md.append("")
        elif kind=="link":
            label,url=value
            add_link(label,url)
            md.extend([f"[{label}](<{url}>)",""])
foot=sec.footer.paragraphs[0]
foot.alignment=WD_ALIGN_PARAGRAPH.RIGHT
field=OxmlElement("w:fldSimple")
field.set(qn("w:instr"),"PAGE")
foot._p.append(field)
doc.core_properties.title="Архитектура и прототип Chronos"
doc.core_properties.author="Нуруллин Эльмир и Душкин Владимир"
doc.save(ROOT/"Chronos_ЛР2.docx")
(ROOT/"architecture.md").write_text("\n".join(md),encoding="utf-8")
print(f"Built {len(PAGES)} report pages")
