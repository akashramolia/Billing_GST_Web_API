// Makes the sample supplier bills used by PurchaseBillPdfTest (invented firms). Run: node make.cjs
const { chromium } = require('playwright');
const path = require('path');
const css = `body{font:12px Arial;margin:24px}table{border-collapse:collapse;width:100%}td,th{border:1px solid #000;padding:4px 6px;vertical-align:top}.n{text-align:right}h1{margin:0;text-align:center;font-size:24px}.c{text-align:center}.b{font-weight:bold}`;
const own = '24AAACC1206D1ZM';

const memo = `<h1>SHIV INDUSTRIES</h1><div class=c>Survey No. 21, Shed No. 3, Industrial Area<br>80 Feet Road, Rajkot Gujarat 360022</div>
<table><tr><td>Debit Memo</td><td class=c><b>TAX INVOICE</b></td><td class=n>Original</td></tr></table>
<table><tr><td width=60%>M/s. : <b>My Shop</b><br>12 Main Road, Rajkot - 360004<br>Place of Supply : 24-Gujarat<br>GSTIN No. : ${own}</td><td>Invoice No. : <b>SI/73/26-27</b><br>Date : <b>23/08/2026</b><br>L.R.No. :<br>Order No :</td></tr></table>
<table><tr><th>SrNo<th>Product Name<th>HSN/SAC<th>Qty<th>Rate<th>GST%<th>Amount</tr>
<tr style="height:300px"><td>1<td>MEMORY CHESS<td>9503<td class=n>30.000<td class=n>65.00<td class=n>5.0<td class=n>1950.00</tr></table>
<table><tr><td width=65%>GSTIN No.: 24ABCFS1234K1ZD &nbsp; MSME No. : UDYAM-GJ-20-0000001<br>Bank Name : CANARA BANK<br>Bank A/c. No. : 120000000001<br>Total GST : Ninety Seven And Fifty Paise Only<br>Bill Amount : Two Thousand Forty Eight Only</td>
<td><table><tr><td>Sub Total<td><td class=n>1950.00<tr><td>Taxable Amount<td><td class=n>1950.00<tr><td>CGST<td>2.5%<td class=n>48.75<tr><td>SGST<td>2.5%<td class=n>48.75<tr><td>Round Off<td><td class=n>0.50<tr><td>Grand Total<td><td class=n>2,048.00</table></td></tr></table>
<div class=n>For, SHIV INDUSTRIES</div><div>Terms & Condition :<br>1. Goods once sold will not be taken back.<br>2. Interest @18% p.a. will be charged</div>`;

// Boxed layout: values under their labels, notes below items, tax rows inside the table, two GST rates, HSN table.
const boxed = `<div class="c b">Tax Invoice</div><table><tr><td width=50% rowspan=3><b>Laxmi Trading Co.</b><br>4, Market Yard<br>Ahmedabad<br>GSTIN/UIN: 24AAACL4567M1Z8<br>State Name : Gujarat, Code : 24<td>Invoice No.<br><b>LTC/118</b><td>Dated<br><b>5-Sep-26</b><tr><td>Delivery Note<br><td>Mode/Terms of Payment<br><b>30 Days</b><tr><td>Buyer's Order No.<br>PO-9<td>Dated<br>1-Sep-26
<tr><td>Buyer (Bill to)<br><b>My Shop</b><br>12 Main Road<br>GSTIN/UIN : ${own}<br>State Name : Gujarat, Code : 24<td colspan=2>Terms of Delivery</table>
<table><tr><th>Sl<br>No.<th width=38%>Description of Goods<th>HSN/SAC<th>GST<br>Rate<th>Quantity<th>Rate<th>per<th>Disc. %<th>Amount</tr>
<tr><td>1<td><b>Steel Pipe 20 mm</b><br><i>Batch A-12</i><td>7306<td class=n>18 %<td class=n><b>12.500 Kgs</b><td class=n>82.40<td>Kgs<td class=n>5 %<td class=n><b>978.50</b></tr>
<tr><td>2<td><b>Paper Bags</b><td>48194000<td class=n>5 %<td class=n><b>1,000 Nos</b><td class=n>1.25<td>Nos<td><td class=n><b>1,250.00</b></tr>
<tr><td><td class=n><b>Freight Charges</b><td><td class=n>18 %<td><td><td><td><td class=n><b>150.00</b></tr>
<tr><td><td class=n><b>CGST</b><td><td><td><td><td><td class=n><b>132.82</b></tr><tr><td><td class=n><b>SGST</b><td><td><td><td><td><td class=n><b>132.82</b></tr>
<tr><td><td><i>Less :</i> <b>Round Off</b><td><td><td><td><td><td class=n><b>(-)0.14</b></tr>
<tr><td><td class=n>Total<td><td><td><td><td><td class=n><b>₹ 2,644.00</b></tr></table>
Amount Chargeable (in words) E. & O.E<br><b>INR Two Thousand Six Hundred Forty Four Only</b>
<table><tr><th rowspan=2>HSN/SAC<th rowspan=2>Taxable Value<th colspan=2>CGST<th colspan=2>SGST/UTGST<th rowspan=2>Total Tax Amount</tr><tr><th>Rate<th>Amount<th>Rate<th>Amount</tr><tr><td>7306<td class=n>1,128.50<td>9%<td>101.57<td>9%<td>101.57<td>203.14<tr><td>48194000<td class=n>1,250.00<td>2.50%<td>31.25<td>2.50%<td>31.25<td>62.50<tr><td>Total<td class=n>2,378.50<td><td>132.82<td><td>132.82<td>265.64</table>
<div class=n>for Laxmi Trading Co.<br><br>Authorised Signatory</div>`;

// Online software: other state (IGST), wrapped names, unit in the quantity, taxable column, original and duplicate copies.
const online = (copy) => `<div style="page-break-after:always"><div style="float:right" class=n><b>TAX INVOICE</b><br>${copy}</div><div style="font-size:18px" class=b>Bright Home Products Pvt Ltd</div>Plot 9, MIDC Andheri<br>Mumbai, Maharashtra - 400093<br>GSTIN: 27AABCB5678K1Z9<br>Phone: 9800000000
<table><tr><td>Bill To<br><b>My Shop</b><br>GSTIN: ${own}<td>Invoice #: BHP-2026-0412<br>Invoice Date: 14 Aug 2026<br>Due Date: 13 Sep 2026</table>
<table><tr><th>#<th width=26%>Item<th>HSN/ SAC<th>Qty<th>Price/ Unit<th>Discount<th>Taxable Value<th>IGST<th>Amount</tr>
<tr><td>1<td>Cotton printed double bed sheet with two pillow covers<td>6304<td class=n>10 PCS<td class=n>₹450.00<td class=n>₹100.00<td class=n>₹4,400.00<td class=n>₹220.00<br>(5%)<td class=n>₹4,620.00
<tr><td>2<td>Water bottle 1 litre<td>39233090<td class=n>24 PCS<td class=n>₹85.50<td class=n>₹0.00<td class=n>₹2,052.00<td class=n>₹369.36<br>(18%)<td class=n>₹2,421.36
<tr><td><td><b>Total</b><td><td class=n>34<td><td class=n>₹100.00<td class=n>₹6,452.00<td class=n>₹589.36<td class=n>₹7,041.36</table>
<div class=n>Taxable Amount ₹6,452.00<br>IGST @5% ₹220.00<br>IGST @18% ₹369.36<br>Total Amount ₹7,041.36</div>Bank: HDFC<br>For Bright Home Products Pvt Ltd</div>`;

// Rates that include GST, no GST column, freight only in the totals.
const inclusive = `<h1>Om Stationers</h1><div class=c>Station Road, Surat 395003<br>GSTIN : 24AAAPO1111A1ZT &nbsp; Mob : 9811111111</div>
<table><tr><td>Bill No. 552<td>Date : 01-07-2026<tr><td colspan=2>To, My Shop, Rajkot</table>
<table><tr><th>No.<th width=50%>Particulars<th>Qty.<th>Rate<th>Amount<tr><td>1<td>Register 200 page<td class=n>10<td class=n>118.00<td class=n>1180.00<tr><td>2<td>Ball pen box<td class=n>4<td class=n>236.00<td class=n>944.00<tr><td><td>Total<td class=n>14<td><td class=n>2124.00</table>
<div class=n>Taxable Value 1800.00<br>CGST 9% 162.00<br>SGST 9% 162.00<br>Net Amount 2124.00</div><div class=n>For Om Stationers</div>`;

// Figures centred beside wrapped names, GST amount above its %, a sub total that includes GST.
const centred = `<div class=c>Tax Invoice</div><table><tr><td width=50%><b>Nova International</b><br>Shed No. 2, Industrial Area, Rajkot, Gujarat, 360022<br>Phone no.: +91 90000 00000<br>GSTIN: 24ABCFS1234K1ZD<td>Invoice No.<br><b>NOVA2627195</b><td>Date<br><b>04-07-2026</b><tr><td>Bill To<br><b>My Shop</b><br>GSTIN Number: ${own}<td colspan=2>Ship To<br>12 Main Road</table>
<style>.m td{vertical-align:middle}.m .n{white-space:nowrap}</style><table class=m><tr><th>#<th width=22%>Item name<th>HSN/ SAC<th>Quantity<th>Unit<th>Rate<th>Taxable amount<th>GST<th>Amount
<tr><td>1<td>F407 - MEMORY CHESS GAME<td>9503<td class=n>30<td>Nos<td class=n>₹ 88.00<td class=n>₹ 2,640.00<td class=n>₹ 132.00<br>(5.0%)<td class=n>₹ 2,772.00
<tr><td>2<td>F303A - GEOMETRIC SHAPE STACKER<td>950300<td class=n>30<td>Nos<td class=n>₹ 34.00<td class=n>₹ 1,020.00<td class=n>₹ 51.00<br>(5.0%)<td class=n>₹ 1,071.00
<tr><td><td>Total<td><td class=n>60<td><td><td class=n>₹ 3,660.00<td class=n>₹ 183.00<td class=n>₹ 3,843.00</table>
<div class=n>Sub Total ₹ 3,843.00<br>Total ₹ 3,843.00</div>
<table><tr><th>HSN/ SAC<th>Taxable amount<th>CGST Rate<th>Amount<th>SGST Rate<th>Amount<th>Total Tax Amount<tr><td>9503<td>₹ 2,640.00<td>2.5%<td>₹ 66.00<td>2.5%<td>₹ 66.00<td>₹ 132.00<tr><td>950300<td>₹ 1,020.00<td>2.5%<td>₹ 25.50<td>2.5%<td>₹ 25.50<td>₹ 51.00<tr><td>Total<td>₹ 3,660.00<td><td>₹ 91.50<td><td>₹ 91.50<td>₹ 183.00</table><div class=n>For: Nova International</div>`;

const many = `<h1>SHIV INDUSTRIES</h1><div class=c>Rajkot 360022</div><table><tr><td>M/s. My Shop<br>GSTIN No. : ${own}<td>Invoice No. : SI/90<br>Date : 02/09/2026</table>
<table><thead><tr><th>Sr<th>Product Name<th>HSN<th>Qty<th>Unit<th>Rate<th>GST%<th>Amount</tr></thead>${Array.from({ length: 70 }, (_, i) => `<tr><td>${i + 1}<td>Toy ${i + 1}<td>9503<td class=n>${i + 1}<td>PCS<td class=n>10.00<td class=n>12<td class=n>${(i + 1) * 10}.00`).join('')}</table>
<div class=n>Taxable Amount 24,850.00<br>CGST 6% 1,491.00<br>SGST 6% 1,491.00<br>Grand Total 27,832.00</div>GSTIN No.: 24ABCFS1234K1ZD<div class=n>For, SHIV INDUSTRIES</div>`;

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  for (const [name, html] of Object.entries({ memo, boxed, online: online('Original for Recipient') + online('Duplicate for Transporter'), inclusive, centred, 'two-pages': many })) {
    await page.setContent(`<meta charset=utf-8><style>${css}</style>${html}`);
    await page.pdf({ path: path.join(__dirname, name + '.pdf'), format: 'A4' });
  }
  await page.setContent('<div style="width:300px;height:300px;background:#888"></div>');
  await page.pdf({ path: path.join(__dirname, 'scanned.pdf'), format: 'A4' });
  await browser.close();
})();

// Crystal Reports draws a line in pieces ("Amou" "nt") without giving each piece its place; loading and forwarding with GST
// are below the table, the loading figure a little above its label.
const pieces = () => {
  const text = [];
  const at = (x, y, size, s) => {
    const parts = s.match(/.{1,4}/g).map((p) => `(${p.replace(/[()\\]/g, '\\$&')}) Tj`);
    text.push(`BT 1 0 0 1 ${x} ${y} Tm /F1 ${size} Tf ${parts.join(' ')} ET`);
  };
  [
    [31, 782, 11, 'SHREE NOVA BRIGHT STEEL LTD'], [31, 769, 6, 'Unit-3: 9, Industrial Area, Dhebar Road, Rajkot-360002, Gujarat'], [31, 749, 6, 'Phone No : 9000000000'], [31, 739, 6, 'GST : 24ABCFS1234K1ZD'],
    [271, 722, 11, 'TAX INVOICE'], [33, 636, 7, 'Invoice No'], [105, 636, 7, ': N-3 /2982'], [201, 636, 7, 'Date'], [239, 636, 7, ': 25-12-2026'], [458, 636, 7, 'Original For Buyer'],
    [458, 621, 7, 'Duplicate for Transporter'], [201, 610, 7, 'DueDate'], [239, 610, 7, ': 31-12-2026'], [458, 610, 7, 'Triplicate For Assessee'],
    [32, 593, 7, 'Buyer Name & Address'], [32, 580, 7, 'MY SHOP'], [33, 565, 7, '12 Main Road, Rajkot - 360004'], [33, 521, 7, `GST NO : ${own}`],
    [34, 467, 6, 'Sr.'], [232, 467, 6, 'HSN Code'], [482, 467, 6, 'Rate Per'], [530, 467, 6, 'Amount in'],
    [108, 464, 6, 'Item Description'], [285, 464, 6, 'Bundles'], [336, 464, 6, 'Color Code'], [410, 464, 6, 'Quantity'], [452, 464, 6, 'Unit'], [33, 457, 6, 'No.'], [482, 457, 6, 'Unit (Rs)'], [539, 457, 6, '(Rs)'],
    [38, 435, 6, '1'], [47, 435, 6, 'BRIGHT BAR - EN8D - HEX - 12.70 MM (0500)'], [238, 435, 6, '721550'], [294, 435, 6, '1'], [342, 435, 6, 'GREEN'], [416, 435, 6, '154.00'], [452, 435, 6, 'kgs'], [492, 435, 6, '88.000'], [538, 435, 6, '13552.00'],
    [409, 232, 6, '154.00'], [538, 232, 6, '13552.00'], [32, 227, 9, 'Net Amount in Words : Rs Sixteen Thousand Three Hundred'], [32, 213, 9, 'Thirty-Four Only'],
    [549, 209, 6, '40.00'], [440, 205, 6, 'LOADING & UNLOADING'], [141, 194, 6, 'BANK DETAILS'], [476, 194, 6, 'FORWORDING'], [545, 194, 6, '250.00'],
    [486, 182, 6, 'SGST@9 %'], [542, 182, 6, '1245.78'], [486, 170, 6, 'CGST@9 %'], [542, 170, 6, '1245.78'], [482, 158, 6, 'ROUND OFF'], [553, 158, 6, '0.44'], [477, 141, 6, 'Net Amount'], [538, 141, 6, '16334.00'],
    [34, 119, 7, '1) Interest will be charged if this invoice is not paid by due date.'], [163, 48, 7, 'This is an IRN validated invoice, hence not required signature.'],
  ].forEach((t) => at(...t));
  const stream = text.join('\n');
  const objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 841] /Contents 5 0 R /Resources << /Font << /F1 4 0 R >> >> >>',
    `<< /Type /Font /Subtype /TrueType /BaseFont /Arial /Encoding /WinAnsiEncoding /FirstChar 32 /LastChar 126 /Widths [${Array(95).fill(500).join(' ')}] >>`, `<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`];
  let out = '%PDF-1.4\n';
  const offsets = objects.map((o, i) => { const n = out.length; out += `${i + 1} 0 obj\n${o}\nendobj\n`; return n; });
  const xref = out.length;
  out += `xref\n0 6\n0000000000 65535 f \n${offsets.map((n) => `${String(n).padStart(10, '0')} 00000 n \n`).join('')}trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
  require('fs').writeFileSync(require('path').join(__dirname, 'pieces.pdf'), out, 'latin1');
};
pieces();
