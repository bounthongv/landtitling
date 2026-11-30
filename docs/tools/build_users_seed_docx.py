# -*- coding: utf-8 -*-
"""Markdown -> DOCX in the project's house style (A4, Times New Roman, green headings).

Usage:
    python docs/tools/build_users_seed_docx.py [src.md] [out.docx]

Handles the subset used by docs/*.md: #/##/### headings, paragraphs, "-"/"*"
bullets, numbered lists, pipe tables, **bold**, `code`, and blank-line
separation. Not a general Markdown converter (no links, images, nested lists).
"""
import os
import re
import sys
from datetime import datetime, timezone

from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Mm, Pt, RGBColor

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
SRC = sys.argv[1] if len(sys.argv) > 1 else os.path.join(REPO, "docs", "10a-users-seed-la.md")
OUT = sys.argv[2] if len(sys.argv) > 2 else os.path.join(REPO, "docs", "10a-users-seed-la.docx")

INLINE = re.compile(r"(\*\*.+?\*\*|`[^`]+`)")


def add_runs(par, text, bold=False):
    """Split **bold** and `code` spans into runs.

    Recurses into bold so `code` nested inside **…** is still code (the source
    uses **…`demo1234`** and the backticks must not survive into the document).
    """
    for part in INLINE.split(text):
        if not part:
            continue
        if part.startswith("**") and part.endswith("**"):
            add_runs(par, part[2:-2], bold=True)
        elif part.startswith("`") and part.endswith("`"):
            run = par.add_run(part[1:-1])
            run.font.name = "Consolas"
            run.font.size = Pt(9.5)
            run.bold = bold
        else:
            par.add_run(part).bold = bold


def parse(md):
    blocks, i = [], 0
    lines = md.splitlines()
    while i < len(lines):
        line = lines[i]
        s = line.strip()
        if not s:
            i += 1
            continue
        m = re.match(r"^(#{1,3})\s+(.*)$", s)
        if m:
            blocks.append(("h", len(m.group(1)), m.group(2).strip()))
            i += 1
            continue
        if s.startswith("|"):
            rows = []
            while i < len(lines) and lines[i].strip().startswith("|"):
                cells = [c.strip() for c in lines[i].strip().strip("|").split("|")]
                if not all(re.fullmatch(r":?-{2,}:?", c) for c in cells if c):
                    rows.append(cells)
                i += 1
            if rows:
                width = max(len(r) for r in rows)
                rows = [r + [""] * (width - len(r)) for r in rows]
                blocks.append(("table", rows[0], rows[1:]))
            continue
        m = re.match(r"^[-*]\s+(.*)$", s)
        if m:
            items = []
            while i < len(lines):
                mm = re.match(r"^[-*]\s+(.*)$", lines[i].strip())
                if not mm:
                    break
                items.append(mm.group(1))
                i += 1
            blocks.append(("bullets", items))
            continue
        m = re.match(r"^\d+\.\s+(.*)$", s)
        if m:
            items = []
            while i < len(lines):
                mm = re.match(r"^\d+\.\s+(.*)$", lines[i].strip())
                if not mm:
                    break
                items.append(mm.group(1))
                i += 1
            blocks.append(("numbers", items))
            continue
        # paragraph: gather until a blank line or another block marker
        para = [s]
        i += 1
        while i < len(lines):
            nxt = lines[i].strip()
            if not nxt or nxt.startswith(("|", "#", "- ", "* ")) or re.match(r"^\d+\.\s", nxt):
                break
            para.append(nxt)
            i += 1
        blocks.append(("p", " ".join(para)))
    return blocks


def repeat_header(row):
    trPr = row._tr.get_or_add_trPr()
    if trPr.find(qn("w:tblHeader")) is None:
        el = OxmlElement("w:tblHeader")
        el.set(qn("w:val"), "true")
        trPr.append(el)


def build(src, out):
    md = open(src, encoding="utf-8").read()
    blocks = parse(md)

    doc = Document()
    sec = doc.sections[0]
    sec.page_width, sec.page_height = Mm(210), Mm(297)
    sec.top_margin, sec.bottom_margin = Mm(22), Mm(20)
    sec.left_margin, sec.right_margin = Mm(25), Mm(20)

    # base styles
    normal = doc.styles["Normal"]
    normal.font.name = "Times New Roman"
    normal.font.size = Pt(11)
    for name, size, color in (("Heading 1", 17, "1B5E20"), ("Heading 2", 13.5, "1B5E20"),
                              ("Heading 3", 11.5, "4F81BD")):
        st = doc.styles[name]
        st.font.name = "Times New Roman"
        st.font.size = Pt(size)
        st.font.bold = True
        st.font.color.rgb = RGBColor.from_string(color)

    for b in blocks:
        kind = b[0]
        if kind == "h":
            level, text = b[1], b[2]
            if level == 1 and len(doc.paragraphs) == 0:
                p = doc.add_paragraph()
                add_runs(p, text)
                for r in p.runs:
                    r.font.size = Pt(17)
                    r.font.bold = True
                    r.font.color.rgb = RGBColor.from_string("1B5E20")
            else:
                doc.add_heading(text, level=level)
        elif kind == "p":
            add_runs(doc.add_paragraph(), b[1])
        elif kind == "bullets":
            for it in b[1]:
                add_runs(doc.add_paragraph(style="List Bullet"), it)
        elif kind == "numbers":
            for it in b[1]:
                add_runs(doc.add_paragraph(style="List Number"), it)
        elif kind == "table":
            header, rows = b[1], b[2]
            t = doc.add_table(rows=1 + len(rows), cols=len(header))
            t.style = "Table Grid"
            for j, h in enumerate(header):
                cell = t.rows[0].cells[j]
                cell.text = ""
                add_runs(cell.paragraphs[0], h)
                for r in cell.paragraphs[0].runs:
                    r.font.bold = True
            for i, row in enumerate(rows, start=1):
                for j, val in enumerate(row):
                    cell = t.rows[i].cells[j]
                    cell.text = ""
                    add_runs(cell.paragraphs[0], val)
            repeat_header(t.rows[0])
            for row in t.rows:
                for cell in row.cells:
                    for p in cell.paragraphs:
                        p.paragraph_format.space_before = Pt(2)
                        p.paragraph_format.space_after = Pt(2)
                        for r in p.runs:
                            if r.font.name != "Consolas":
                                r.font.size = Pt(9.5)
            doc.add_paragraph()

    # footer page numbers
    for s in doc.sections:
        p = s.footer.paragraphs[0]
        p.alignment = WD_ALIGN_PARAGRAPH.CENTER
        run = p.add_run()
        for instr in ("PAGE",):
            fld = OxmlElement("w:fldSimple")
            fld.set(qn("w:instr"), instr)
            run._r.addnext(fld)

    # modern layout engine + document properties
    for el in doc.settings.element.iter(qn("w:compatSetting")):
        if el.get(qn("w:name")) == "compatibilityMode":
            el.set(qn("w:val"), "15")
    cp = doc.core_properties
    now = datetime.now(timezone.utc).replace(microsecond=0)
    cp.title = "ບັນຊີເຈົ້າໜ້າທີ່ທີ່ສ້າງໄວ້ແຕ່ຕົ້ນ (Seed)"
    cp.subject = "ລະບົບເກັບເງິນພາສີທີ່ດິນ ແຂວງສະຫວັນນະເຂດ"
    cp.author = "ຫ້ອງການທີ່ດິນ ແລະ ສິ່ງແວດລ້ອມ ແຂວງສະຫວັນນະເຂດ"
    cp.last_modified_by = cp.author
    cp.created = cp.modified = now
    cp.revision = 1
    cp.language = "lo-LA"
    cp.comments = ""

    doc.save(out)
    print("saved", out, "| blocks", len(blocks))


if __name__ == "__main__":
    build(SRC, OUT)
