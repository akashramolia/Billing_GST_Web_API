"""Makes the sample statements used by BankStatementTest. All people, numbers and amounts are invented.

Needs: pip install reportlab pikepdf. Run: python make.py
Each layout copies how a real kind of bank statement is laid out (columns, date style, wrapped text, order).
"""
import pathlib

import pikepdf
from reportlab.lib import colors
from reportlab.lib.pagesizes import A4, landscape
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.platypus import Paragraph, SimpleDocTemplate, Spacer, Table, TableStyle

HERE = pathlib.Path(__file__).parent
SMALL = ParagraphStyle("small", parent=getSampleStyleSheet()["Normal"], fontSize=7, leading=8.5)
HEAD = getSampleStyleSheet()["Normal"]


def inr(n):
    s = f"{abs(n):.2f}"
    whole, frac = s.split(".")
    if len(whole) > 3:
        head, tail = whole[:-3], whole[-3:]
        parts = []
        while head:
            parts.insert(0, head[-2:])
            head = head[:-2]
        whole = ",".join(parts) + "," + tail
    return f"{whole}.{frac}"


def build(name, top, rows, widths, align="TOP", grid=True, right=(), page=A4, encrypt=None, after=()):
    raw = HERE / f"_{name}.pdf"
    doc = SimpleDocTemplate(str(raw), pagesize=page, leftMargin=24, rightMargin=24, topMargin=30, bottomMargin=40, invariant=1)
    style = [("FONTSIZE", (0, 0), (-1, -1), 7), ("LEADING", (0, 0), (-1, -1), 8.5), ("VALIGN", (0, 0), (-1, -1), align)]
    style += [("ALIGN", (c, 0), (c, -1), "RIGHT") for c in right]
    if grid:
        style.append(("GRID", (0, 0), (-1, -1), 0.25, colors.grey))
    body = [[c if not isinstance(c, str) or i == 0 or len(c) < 24 else Paragraph(c, SMALL) for c in r] for i, r in enumerate(rows)]
    table = Table(body, colWidths=widths, repeatRows=1, style=TableStyle(style))
    footer = lambda c, d: (c.setFont("Helvetica", 7), c.drawString(24, 20, f"Page {d.page}  This is a computer generated statement."))
    doc.build([*[Paragraph(t, HEAD) for t in top], Spacer(1, 12), table, Spacer(1, 10), *[Paragraph(t, HEAD) for t in after]], onFirstPage=footer, onLaterPages=footer)
    with pikepdf.open(raw) as pdf:
        kw = {"static_id": True} if encrypt is None or encrypt[1] == 4 or encrypt[1] == 3 else {}
        if encrypt:
            password, revision = encrypt
            kw["encryption"] = pikepdf.Encryption(user=password, owner="bank-owner", R=revision, aes=revision >= 4, metadata=revision >= 4)
        pdf.save(HERE / f"{name}.pdf", **kw)
    raw.unlink()


# 1. Two-digit years, reference column, withdrawal and deposit columns, long text over lines and over pages.
bal = 100000.0
rows = [["Date", "Narration", "Chq./Ref.No.", "Value Dt", "Withdrawal Amt.", "Deposit Amt.", "Closing Balance"]]
sample = [
    ("NEFT CR-SBIN0001234-MEHTA TEXTILES-SHREE GANESH TRADERS-SBINN52026040112345678", "SBINN52026040112", 59000, "D"),
    ("UPI-RAVI PATEL-RAVIPATEL@OKBANK-609112345678-PAYMENT FROM PHONE", "609112345678", 2500, "W"),
    ("CHQ PAID-MICR CTS-AH-KIRAN PACKAGING", "000451", 18450.5, "W"),
    ("ATW-512345XXXXXX1234-S1ANAH01-AHMEDABAD", "4512", 10000, "W"),
    ("IMPS-609200112233-NILKANTH STORES-HDFC-XXXXXXXX9087-INVOICE 45", "609200112233", 11800, "D"),
    ("SMS CHARGES 010126-310326 INCL GST", "MIR2609", 17.7, "W"),
]
for i in range(66):
    text, ref, amt, side = sample[i % 6]
    amt = amt + i
    bal += amt if side == "D" else -amt
    d = f"{1 + i // 3:02d}/04/26"
    rows.append([d, text, ref, d, inr(amt) if side == "W" else "", inr(amt) if side == "D" else "", inr(bal)])
build("ref-column-two-pages", ["Shree Ganesh Traders", "Account No : 50200012345678", "Cust ID : 87654321", "RTGS/NEFT IFSC : HDFC0000123", "Statement From : 01/04/2026 To : 30/04/2026"],
      rows, [44, 180, 82, 44, 62, 62, 68], right=(4, 5, 6), grid=False, encrypt=("87654321", 4),
      after=["STATEMENT SUMMARY :-", "Opening Balance Dr Count Cr Count Debits Credits Closing Bal", f"1,00,000.00 44 22 1,000.00 2,000.00 {inr(bal)}"])

# 2. Date over two lines ("1 Apr" / "2026"), debit and credit columns with a grid.
rows = [["Txn Date", "Value\nDate", "Description", "Ref No./Cheque\nNo.", "Debit", "Credit", "Balance"]]
bal = 25000.0
for day, text, ref, amt, side in [
    (1, "TO TRANSFER-UPI/DR/609212345678/KIRAN PA/YESB/q123/Payment--", "TRANSFER TO 4897", 1200, "W"),
    (2, "BY TRANSFER-NEFT*ICIC0000104*ICICN2026*MEHTA TEXTILES--", "TRANSFER FROM 99", 45000, "D"),
    (2, "CASH DEPOSIT-CASH DEPOSIT SELF--", "", 30000, "D"),
    (30, "CREDIT INTEREST--", "", 212, "D"),
]:
    bal += amt if side == "D" else -amt
    when = f"{day} Apr\n2026"
    rows.append([when, when, text, ref, inr(amt) if side == "W" else "", inr(amt) if side == "D" else "", inr(bal)])
build("date-on-two-lines", ["Account Name : SHREE GANESH TRADERS", "Account Number : 00000039876543210", "IFS Code : SBIN0001234", "Account Statement from 1 Apr 2026 to 30 Apr 2026", "Balance as on 1 Apr 2026 : 25,000.00"],
      rows, [44, 44, 190, 90, 60, 60, 62], right=(4, 5, 6), encrypt=("55512140285", 3))

# 3. Serial number first, two date columns, text centred in the row, two-line headings.
rows = [["S No.", "Value Date", "Transaction\nDate", "Cheque\nNumber", "Transaction Remarks", "Withdrawal\nAmount (INR)", "Deposit\nAmount (INR)", "Balance\n(INR)"]]
bal = 5000.0
for i, (text, chq, amt, side) in enumerate([
    ("UPI/609312345678/Oil change/ravi.patel@okaxis/Axis Bank Ltd/ICI1234567890abcdef/", "-", 750, "W"),
    ("NEFT-HDFCN52026040212345678-NILKANTH STORES-INVOICE 45 AND 46 PART PAYMENT-50200098765432-HDFC0000123", "-", 88500, "D"),
    ("BIL/INFT/EDA1234567/Rent April/KRISHNA ESTATE", "-", 22000, "W"),
    ("CLG/KIRAN PACKAGING/000123/HDF/05.04.2026", "000123", 9999.99, "W"),
]):
    bal += amt if side == "D" else -amt
    d = f"{3 + i:02d}/04/2026"
    rows.append([str(i + 1), d, d, chq, text, inr(amt) if side == "W" else "0.00", inr(amt) if side == "D" else "0.00", inr(bal)])
build("serial-and-centred", ["Statement of Transactions in Saving Account Number: 123401567890 in INR", "RAMESH BHAI PATEL", "for the period April 01, 2026 - April 30, 2026"],
      rows, [28, 52, 54, 46, 160, 66, 66, 66], right=(5, 6, 7), align="MIDDLE", encrypt=("rame1402", 6))

# 4. One amount column with (Dr)/(Cr) after the figure.
rows = [["Date", "Narration", "Chq/Ref No", "Withdrawal (Dr)/\nDeposit (Cr)", "Balance"]]
bal = 10000.0
for d, text, ref, amt, side in [
    ("05-04-2026", "UPI/MEHTA TEXTILES/609412345678/UPI", "UPI-609400001", 5000, "D"),
    ("06-04-2026", "PCD/1234/BIG BAZAAR/AHMEDABAD", "609500123", 1299, "W"),
    ("07-04-2026", "Chrg: Debit Card Annual Fee", "", 235.41, "W"),
]:
    bal += amt if side == "D" else -amt
    rows.append([d, text, ref, f"{inr(amt)}({'Cr' if side == 'D' else 'Dr'})", f"{inr(bal)}(Cr)"])
build("one-amount-column", ["RAMESH PATEL", "Cust.Reln.No. 11223344", "Account No. 9811223344", "IFSC KKBK0002583"], rows, [60, 200, 90, 90, 90], right=(3, 4))

# 5. Newest entry first, separate DR/CR column, month names, landscape.
rows = [["TRAN DATE", "PARTICULARS", "AMOUNT", "DR/CR", "BALANCE"]]
bal = -2000.0
newest = []
for d, text, amt, side in [
    ("10-Apr-2026", "NEFT/MEHTA TEXTILES/INV 12", 20000, "D"),
    ("11-Apr-2026", "RTGS/KIRAN PACKAGING/PO 9", 6000, "W"),
    ("11-Apr-2026", "RTGS/KIRAN PACKAGING/PO 10", 6000, "W"),
    ("12-Apr-2026", "GST PAYMENT CBIC", 4000, "W"),
]:
    bal += amt if side == "D" else -amt
    newest.insert(0, [d, text, inr(amt), "CR" if side == "D" else "DR", inr(bal) + (" Cr" if bal >= 0 else " Dr")])
build("newest-first", ["Shree Ganesh Traders", "A/c 912020001234567", "UTIB0000456"], rows + newest, [80, 330, 90, 50, 110], right=(2, 4), page=landscape(A4))

# 6. A scanned page: no text at all.
with pikepdf.new() as pdf:
    pdf.add_blank_page(page_size=(595, 842))
    pdf.save(HERE / "scanned.pdf", static_id=True)
