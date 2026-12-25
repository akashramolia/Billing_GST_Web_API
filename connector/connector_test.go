package main

import (
	"compress/gzip"
	"context"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"
)

// fakeTally answers like Tally: UTF-16 in, UTF-16 out, and characters XML does not allow.
func fakeTally(t *testing.T, answer func(request string) string) (int, *[]string) {
	t.Helper()
	asked := &[]string{}
	s := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		text := decode(raw)
		*asked = append(*asked, text)
		_, _ = w.Write(encodeUTF16(answer(text)))
	}))
	t.Cleanup(s.Close)
	u, _ := url.Parse(s.URL)
	port, _ := strconv.Atoi(u.Port())
	return port, asked
}

const companies = `<ENVELOPE><BODY><DATA><COLLECTION><COMPANY NAME="A &amp; B Traders"><GUID TYPE="String">guid-1</GUID></COMPANY><COMPANY NAME=""><GUID/></COMPANY></COLLECTION></DATA></BODY></ENVELOPE>`

func TestReadsCompaniesAndRecords(t *testing.T) {
	port, asked := fakeTally(t, func(r string) string {
		if strings.Contains(r, "AristoCompany") {
			return companies
		}
		return `<ENVELOPE><BODY><DATA><COLLECTION><LEDGER NAME="₹ रमेश"><PARENT>&#4; Primary</PARENT></LEDGER></COLLECTION></DATA></BODY></ENVELOPE>`
	})
	tally := newTally(port)
	list, err := tally.Companies(context.Background())
	if err != nil || len(list) != 1 || list[0] != (Company{"A & B Traders", "guid-1"}) {
		t.Fatalf("companies: %v %v", list, err)
	}
	after := int64(12)
	text, err := tally.Export(context.Background(), "A & B Traders", Task{Object: "Voucher", Fields: []string{"GUID", "AllLedgerEntries.BillAllocations.Name"}, From: "2026-04-01", To: "2026-04-30", AfterAlterID: &after, IDs: []int64{4, 5}})
	if err != nil || !strings.Contains(text, "₹ रमेश") || strings.Contains(text, "&#4;") {
		t.Fatalf("export: %q %v", text, err)
	}
	for _, want := range []string{"<SVCURRENTCOMPANY>A &amp; B Traders</SVCURRENTCOMPANY>", `<SVFROMDATE TYPE="Date">1-Apr-2026</SVFROMDATE>`, "$AlterID &gt; 12", "$MasterID = 4 OR $MasterID = 5", "$Date &gt;= ##SVFROMDATE", "<TYPE>Voucher</TYPE>"} {
		if !strings.Contains((*asked)[1], want) {
			t.Errorf("the request misses %s:\n%s", want, (*asked)[1])
		}
	}
}

func TestAsksOnlyForWhatItKnows(t *testing.T) {
	port, asked := fakeTally(t, func(string) string { return "" })
	for _, k := range []Task{
		{Object: "Company", Fields: []string{"Name"}},
		{Object: "Ledger", Fields: []string{"Name</FETCH><X>"}},
		{Object: "Ledger"},
		{Object: "Ledger", Fields: []string{"Name"}, From: "x", To: "2026-04-01"},
	} {
		if _, err := newTally(port).Export(context.Background(), "A", k); err == nil {
			t.Errorf("%v was accepted", k)
		}
	}
	if len(*asked) != 0 {
		t.Error("Tally was asked")
	}
}

func TestExplainsAnAnswerWithoutData(t *testing.T) {
	port, _ := fakeTally(t, func(string) string { return "<RESPONSE>Unknown Request, cannot be processed</RESPONSE>" })
	_, err := newTally(port).Export(context.Background(), "A", Task{Object: "Ledger", Fields: []string{"Name"}})
	if err == nil || !strings.Contains(err.Error(), "Unknown Request") {
		t.Fatal(err)
	}
}

func TestSavesMastersThenVoucher(t *testing.T) {
	port, asked := fakeTally(t, func(r string) string {
		if strings.Contains(r, "All Masters") {
			return "<RESPONSE><CREATED>2</CREATED><ERRORS>0</ERRORS></RESPONSE>"
		}
		return "<ENVELOPE><BODY><DATA><IMPORTRESULT><CREATED>0</CREATED><ERRORS>1</ERRORS><LASTVCHID>0</LASTVCHID></IMPORTRESULT><LINEERROR>Ledger 'X' does not exist!</LINEERROR></DATA></BODY></ENVELOPE>"
	})
	out, err := newTally(port).Import(context.Background(), "A", []Part{
		{"masters", `<TALLYMESSAGE xmlns:UDF="TallyUDF"><LEDGER NAME="X" ACTION="Create"><PARENT>&#4; Primary</PARENT></LEDGER></TALLYMESSAGE>`},
		{"voucher", `<TALLYMESSAGE><VOUCHER REMOTEID="a" ACTION="Create"><DATE>20260401</DATE></VOUCHER></TALLYMESSAGE>`},
	})
	if err != nil || len(out) != 2 || out[0].Created != 2 || out[1].Errors != 1 || out[1].LineErrors[0] != "Ledger 'X' does not exist!" {
		t.Fatalf("%+v %v", out, err)
	}
	if !strings.Contains((*asked)[0], "@@DUPIGNORECOMBINE") || !strings.Contains((*asked)[1], "@@DUPMODIFY") || !strings.Contains((*asked)[0], "&#4; Primary") {
		t.Error("wrong import request")
	}
}

func TestNeverSavesAnythingElse(t *testing.T) {
	port, asked := fakeTally(t, func(string) string { return "" })
	for _, p := range []Part{
		{"masters", `<TALLYMESSAGE><LEDGER NAME="X" ACTION="Delete"/></TALLYMESSAGE>`},
		{"masters", `<TALLYMESSAGE><LEDGER NAME="X" ACTION="Alter"/></TALLYMESSAGE>`},
		{"masters", `<TALLYMESSAGE><VOUCHER ACTION="Create"/></TALLYMESSAGE>`},
		{"masters", `<TALLYMESSAGE><COMPANY NAME="X"/></TALLYMESSAGE>`},
		{"voucher", `<TALLYMESSAGE><VOUCHER ACTION="Delete"/></TALLYMESSAGE>`},
		{"voucher", `<TALLYMESSAGE><VOUCHER ACTION="Create"><ISDELETED>Yes</ISDELETED></VOUCHER></TALLYMESSAGE>`},
		{"voucher", `<TALLYMESSAGE><VOUCHER ACTION="Create"/><VOUCHER ACTION="Create"/></TALLYMESSAGE>`},
		{"voucher", `</REQUESTDATA><TALLYMESSAGE><VOUCHER ACTION="Create"/></TALLYMESSAGE>`},
		{"voucher", `<TALLYMESSAGE></TALLYMESSAGE></R><TDL/><R>`},
		{"voucher", ``}, {"report", `<TALLYMESSAGE><VOUCHER/></TALLYMESSAGE>`},
	} {
		if _, err := newTally(port).Import(context.Background(), "A", []Part{p}); err == nil {
			t.Errorf("accepted: %s", p.XML)
		}
	}
	if len(*asked) != 0 {
		t.Error("Tally was asked")
	}
	if err := checkPart(Part{"voucher", `<TALLYMESSAGE><VOUCHER ACTION="Cancel" TAGNAME="MASTER ID" TAGVALUE="5"/></TALLYMESSAGE>`}); err != nil {
		t.Error("cancel was refused")
	}
}

func TestDecodesOtherEncodings(t *testing.T) {
	be := encodeUTF16("<A>₹😀</A>")
	for i := 0; i < len(be); i += 2 {
		be[i], be[i+1] = be[i+1], be[i]
	}
	for name, raw := range map[string][]byte{"utf-8": []byte("<A>₹😀</A>"), "bom": append([]byte{0xEF, 0xBB, 0xBF}, "<A>₹😀</A>"...), "utf-16le": encodeUTF16("<A>₹😀</A>"), "no bom": encodeUTF16("<A>₹😀</A>")[2:], "utf-16be": be} {
		if got := decode(raw); got != "<A>₹😀</A>" {
			t.Errorf("%s: %q", name, got)
		}
	}
	if got := cleanXML("a\x04b&#4;c&#x1F;d&#10;&#13;&#40;"); got != "abcd&#10;&#13;&#40;" {
		t.Errorf("%q", got)
	}
}

func testConfig(t *testing.T, server string, port int) *Config {
	c := loadConfig(t.TempDir(), server)
	if err := c.SetPort(port); err != nil {
		t.Fatal(err)
	}
	return c
}

func TestOneRoundOfWork(t *testing.T) {
	port, _ := fakeTally(t, func(r string) string { return companies })
	results := map[string]string{}
	polls := 0
	s := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer tok" {
			w.WriteHeader(401)
			return
		}
		if strings.HasSuffix(r.URL.Path, "/poll") {
			polls++
			_, _ = w.Write([]byte(`{"data":{"status":"active","wait":45,"company":"A & B Traders","tasks":[{"id":1,"op":"export","kind":"ledger","object":"Ledger","fields":["Name"]},{"id":2,"op":"export","object":"Company","fields":["Name"]},{"id":3,"op":"dance"}]}}`))
			return
		}
		body := io.Reader(r.Body)
		if r.Header.Get("Content-Type") == "application/gzip" {
			body, _ = gzip.NewReader(r.Body)
		}
		raw, _ := io.ReadAll(body)
		results[r.URL.Path] = string(raw)
		w.WriteHeader(422)
		_, _ = w.Write([]byte(`{"message":"The user started over."}`))
	}))
	defer s.Close()
	c := testConfig(t, s.URL, port)
	if err := c.Pair("tok", "Shop"); err != nil {
		t.Fatal(err)
	}
	if again := loadConfig(filepath.Dir(c.path), s.URL).Get(); again.Token != "tok" || again.Business != "Shop" || again.Port != port {
		t.Fatalf("%+v", again)
	}
	w := newWorker(c)
	wait, err := w.round(context.Background(), c.Get())
	if err != nil || wait != 45*time.Second || len(results) != 3 || polls != 1 {
		t.Fatalf("%v %v %v", wait, err, results)
	}
	if !strings.Contains(results["/tally-connector/tasks/1/result"], "guid-1") || !strings.Contains(results["/tally-connector/tasks/2/result"], "cannot read that") || !strings.Contains(results["/tally-connector/tasks/3/result"], "install the new one") {
		t.Error(results)
	}
	if s := w.Status(); !s.Paired || !s.TallyOpen || s.Company != "A & B Traders" || s.Working != "" {
		t.Errorf("%+v", s)
	}

	// Disconnected in Aristo: the connector forgets its token.
	_ = c.Pair("old", "Shop")
	ctx, cancel := context.WithTimeout(context.Background(), 500*time.Millisecond)
	defer cancel()
	w.Run(ctx)
	if c.Get().Token != "" || !strings.Contains(w.Status().Problem, "new code") {
		t.Errorf("%+v", w.Status())
	}
}

func TestPageIsClosedToOtherSites(t *testing.T) {
	w := newWorker(testConfig(t, "http://127.0.0.1:1", 1))
	p := newPage(w, "127.0.0.1:47650", func() { t.Error("stopped") })
	try := func(method, host, path, key string) int {
		r := httptest.NewRequest(method, "http://"+host+path, strings.NewReader("{}"))
		r.Header.Set("X-Key", key)
		rec := httptest.NewRecorder()
		p.ServeHTTP(rec, r)
		return rec.Code
	}
	for name, code := range map[string]int{
		"rebound host": try("GET", "evil.example:47650", "/", ""), "no key": try("POST", "127.0.0.1:47650", "/quit", ""),
		"wrong key": try("POST", "127.0.0.1:47650", "/quit", "x"), "get": try("GET", "127.0.0.1:47650", "/quit", p.key),
	} {
		if code != http.StatusForbidden {
			t.Errorf("%s: %d", name, code)
		}
	}
	if try("GET", "127.0.0.1:47650", "/", "") != 200 || try("POST", "127.0.0.1:47650", "/status", p.key) != 200 {
		t.Error("the page itself is refused")
	}
}

func TestAnotherVersionIsReplaced(t *testing.T) {
	l, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	host := l.Addr().String()
	w := newWorker(testConfig(t, "http://127.0.0.1:1", 1))
	s := &http.Server{Handler: newPage(w, host, func() { time.AfterFunc(100*time.Millisecond, func() { _ = l.Close() }) })}
	go func() { _ = s.Serve(l) }()
	if stopOther(host) {
		t.Fatal("the same version was stopped")
	}
	w.set(func(s *Status) { s.Version = "0.9" })
	if !stopOther(host) {
		t.Fatal("the other version still runs")
	}
}

func TestBooksOnlyTravelEncrypted(t *testing.T) {
	if checkServer("http://aristo.org.in/api") == nil || checkServer(defaultServer) != nil || checkServer("http://127.0.0.1:8000/api/v1") != nil {
		t.Error("wrong")
	}
	leaked := false
	other := httptest.NewServer(http.HandlerFunc(func(_ http.ResponseWriter, r *http.Request) { leaked = true }))
	defer other.Close()
	s := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, other.URL, http.StatusTemporaryRedirect)
	}))
	defer s.Close()
	var no refused
	if _, err := newAristo(s.URL, "tok").Poll(context.Background(), true, nil); !errors.As(err, &no) || leaked {
		t.Error("followed a redirect", err)
	}
}
