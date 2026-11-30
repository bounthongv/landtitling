# Render a docx to PDF + PNG previews without touching the user's open Word.
# DispatchEx starts a separate Word process, so quitting it cannot close the
# document the user has on screen.
import os
import sys

import win32com.client as win32

src = os.path.abspath(sys.argv[1])
pdf = os.path.abspath(sys.argv[2]) if len(sys.argv) > 2 else src[:-5] + ".pdf"

word = win32.DispatchEx("Word.Application")
word.Visible = False
word.DisplayAlerts = 0
try:
    doc = word.Documents.Open(src.replace("/", "\\"), ReadOnly=True)
    doc.Fields.Update()
    doc.Repaginate()
    pages = doc.ComputeStatistics(2)
    doc.ExportAsFixedFormat(OutputFileName=pdf.replace("/", "\\"), ExportFormat=17)
    doc.Close(False)
finally:
    word.Quit()

print("pages:", pages, "->", pdf)

import pymupdf

d = pymupdf.open(pdf)
outdir = os.path.join(os.path.dirname(pdf), "preview_" + os.path.basename(pdf)[:-4])
os.makedirs(outdir, exist_ok=True)
for i in range(min(len(d), 3)):
    p = os.path.join(outdir, f"page{i+1}.png")
    d[i].get_pixmap(dpi=100).save(p)
    print("png:", p)
print("pdf pages:", len(d))
