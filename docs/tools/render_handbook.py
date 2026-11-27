# Render the handbook to PDF + PNG pages for a visual check.
import os, sys
import win32com.client as win32

docx = os.path.abspath(r"D:/LandTitling/docs/17-user-handbook-lo.docx")
pdf = os.path.abspath(r"D:/LandTitling/docs/17-user-handbook-lo.pdf")

word = win32.Dispatch("Word.Application")
word.Visible = False
word.DisplayAlerts = 0
doc = word.Documents.Open(docx.replace('/', '\\'))
doc.Fields.Update()
try:
    doc.Repaginate()
except Exception:
    pass
pages = doc.ComputeStatistics(2)  # wdStatisticPages
doc.ExportAsFixedFormat(OutputFileName=pdf.replace('/', '\\'), ExportFormat=17)
print("pages:", pages)
doc.Close(False)
word.Quit()

import pymupdf as fitz

# Word does not always carry the document title/author into the PDF; stamp them.
_pdf = fitz.open(pdf)
_pdf.set_metadata({
    "title": "ຄູ່ມືຜູ້ໃຊ້ — ລະບົບເກັບເງິນພາສີທີ່ດິນ (ສະບັບ 1.1)",
    "author": "ຫ້ອງການທີ່ດິນ ແລະ ສິ່ງແວດລ້ອມ ແຂວງສະຫວັນນະເຂດ",
    "subject": "User handbook, Savannakhet land tax payment system",
    "keywords": "land tax, Savannakhet, handbook, Lao",
    "producer": "Microsoft® Word 2024",
})
_pdf.save(pdf, incremental=True, encryption=fitz.PDF_ENCRYPT_KEEP)
_pdf.close()

d = fitz.open(pdf)
out = os.path.abspath(r"D:/LandTitling/docs/tools/handbook_png")
os.makedirs(out, exist_ok=True)
for i in range(min(len(d), 4)):
    pix = d[i].get_pixmap(dpi=110)
    path = os.path.join(out, f"page{i+1}.png")
    pix.save(path)
    print("png:", path)
print("pdf pages:", len(d))
