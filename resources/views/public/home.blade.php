@extends('public.layout')
@section('content')
<div class="wrap">
    <section class="hero">
        <h1>GST billing and double-entry accounting, with Tally export</h1>
        <p>Make GST invoices, record purchases, receipts and payments, and get your trial balance, P&amp;L and GST reports. On the web and on your phone.</p>
        <a class="btn" href="{{ url('/app/register') }}">Create a free account</a>
        &nbsp; <a class="btn alt" href="{{ url('/app/login') }}">Log in</a>
    </section>
    <section class="grid">
        <div class="card"><h3>GST invoices</h3><p>CGST + SGST or IGST worked out for you. Three invoice designs, PDF and WhatsApp sharing.</p></div>
        <div class="card"><h3>Double-entry accounting</h3><p>Sales, purchase, receipt, payment, journal, credit and debit notes post to your ledgers automatically.</p></div>
        <div class="card"><h3>Reports</h3><p>Day book, ledgers, trial balance, P&amp;L, balance sheet, outstanding, stock and GST reports. Export to PDF or Excel.</p></div>
        <div class="card"><h3>Stock with FIFO</h3><p>Products, categories and units with live stock and FIFO valuation.</p></div>
        <div class="card"><h3>Many companies</h3><p>Manage every business you run from one login, each with its own books.</p></div>
        <div class="card"><h3>Import from Excel</h3><p>Bring your clients, suppliers, products and ledgers in from a spreadsheet.</p></div>
    </section>
</div>
@endsection
