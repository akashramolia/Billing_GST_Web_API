package main

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode/utf16"
	"unicode/utf8"
)

// maxAnswer is the largest answer accepted from Tally (UTF-16, so about half of this in characters).
const maxAnswer = 800 << 20

// Tally talks to the XML port of a Tally running on this PC.
type Tally struct {
	URL  string
	http *http.Client
}

// Company is a company that is open in Tally.
type Company struct {
	Name string `json:"name"`
	GUID string `json:"guid"`
}

// Task is one piece of work from Aristo.
type Task struct {
	ID           int64    `json:"id"`
	Op           string   `json:"op"`
	Kind         string   `json:"kind"`
	Object       string   `json:"object"`
	Fields       []string `json:"fields"`
	From         string   `json:"from"`
	To           string   `json:"to"`
	AfterAlterID *int64   `json:"after_alter_id"`
	IDs          []int64  `json:"ids"`
	Parts        []Part   `json:"parts"`
}

// Part is one import: masters or a voucher, as TALLYMESSAGE elements.
type Part struct {
	Kind string `json:"kind"`
	XML  string `json:"xml"`
}

// ImportResult is Tally's answer to one Part.
type ImportResult struct {
	Created       int      `json:"created"`
	Altered       int      `json:"altered"`
	Cancelled     int      `json:"cancelled"`
	Combined      int      `json:"combined"`
	Ignored       int      `json:"ignored"`
	Errors        int      `json:"errors"`
	Exceptions    int      `json:"exceptions"`
	LastVoucherID int      `json:"last_voucher_id"`
	LineErrors    []string `json:"line_errors"`
}

func newTally(port int) *Tally {
	// Tally is on this PC, so a proxy set for the internet must not get these requests.
	return &Tally{URL: fmt.Sprintf("http://127.0.0.1:%d", port), http: &http.Client{Transport: &http.Transport{Proxy: nil, DisableKeepAlives: true}}}
}

func (t *Tally) post(ctx context.Context, body string, timeout time.Duration) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, t.URL, bytes.NewReader(encodeUTF16(body)))
	if err != nil {
		return "", err
	}
	req.Header.Set("Content-Type", "text/xml;charset=utf-16")
	res, err := t.http.Do(req)
	if err != nil {
		return "", err
	}
	defer res.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(res.Body, maxAnswer+1))
	if err != nil {
		return "", err
	}
	if len(raw) > maxAnswer {
		return "", errors.New("the answer from Tally is too large")
	}
	return cleanXML(decode(raw)), nil
}

// Companies lists the companies open in Tally.
func (t *Tally) Companies(ctx context.Context) ([]Company, error) {
	text, err := t.post(ctx, exportXML("Company", []string{"Name", "GUID"}, nil, nil), 20*time.Second)
	if err != nil {
		return nil, err
	}
	var out struct {
		Companies []struct {
			Attr string `xml:"NAME,attr"`
			Name string `xml:"NAME"`
			GUID string `xml:"GUID"`
		} `xml:"BODY>DATA>COLLECTION>COMPANY"`
	}
	if err := unmarshal(text, &out); err != nil {
		return nil, fmt.Errorf("Tally's list of companies could not be read: %w", err)
	}
	list := []Company{}
	for _, c := range out.Companies {
		name := strings.TrimSpace(c.Attr)
		if name == "" {
			name = strings.TrimSpace(c.Name)
		}
		if guid := strings.TrimSpace(c.GUID); name != "" && guid != "" {
			list = append(list, Company{Name: name, GUID: guid})
		}
	}
	return list, nil
}

// objects are the only things Aristo may ask Tally for.
var objects = map[string]bool{"Voucher": true, "Ledger": true, "Group": true, "StockItem": true, "Unit": true, "VoucherType": true}

var fieldName = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9]*(\.[A-Za-z][A-Za-z0-9]*){0,4}$`)

// Export reads what a task asks for.
func (t *Tally) Export(ctx context.Context, company string, k Task) (string, error) {
	if !objects[k.Object] || len(k.Fields) == 0 || len(k.Fields) > 100 {
		return "", errors.New("this version of the connector cannot read that")
	}
	for _, f := range k.Fields {
		if !fieldName.MatchString(f) {
			return "", errors.New("this version of the connector cannot read that")
		}
	}
	vars := []string{"<SVCURRENTCOMPANY>" + escape(company) + "</SVCURRENTCOMPANY>"}
	var filters []string
	if k.From != "" && k.To != "" {
		from, err1 := time.Parse("2006-01-02", k.From)
		to, err2 := time.Parse("2006-01-02", k.To)
		if err1 != nil || err2 != nil {
			return "", errors.New("wrong dates in the request")
		}
		vars = append(vars, `<SVFROMDATE TYPE="Date">`+from.Format("2-Jan-2006")+`</SVFROMDATE>`, `<SVTODATE TYPE="Date">`+to.Format("2-Jan-2006")+`</SVTODATE>`)
		if k.Object == "Voucher" {
			filters = append(filters, "$Date &gt;= ##SVFROMDATE AND $Date &lt;= ##SVTODATE")
		}
	}
	if k.AfterAlterID != nil {
		filters = append(filters, "$AlterID &gt; "+strconv.FormatInt(*k.AfterAlterID, 10))
	}
	if k.IDs != nil {
		if len(k.IDs) == 0 || len(k.IDs) > 200 {
			return "", errors.New("wrong list of entries in the request")
		}
		ids := make([]string, len(k.IDs))
		for i, id := range k.IDs {
			ids[i] = "$MasterID = " + strconv.FormatInt(id, 10)
		}
		filters = append(filters, strings.Join(ids, " OR "))
	}
	text, err := t.post(ctx, exportXML(k.Object, k.Fields, vars, filters), 10*time.Minute)
	if err != nil {
		return "", err
	}
	if !strings.Contains(text, "<COLLECTION") {
		return "", errors.New(refusal(text))
	}
	return text, nil
}

func exportXML(object string, fields []string, vars, filters []string) string {
	var b strings.Builder
	id := "Aristo" + object
	b.WriteString(`<ENVELOPE><HEADER><VERSION>1</VERSION><TALLYREQUEST>Export</TALLYREQUEST><TYPE>Collection</TYPE><ID>` + id + `</ID></HEADER><BODY><DESC><STATICVARIABLES><SVEXPORTFORMAT>$$SysName:XML</SVEXPORTFORMAT>`)
	b.WriteString(strings.Join(vars, ""))
	b.WriteString(`</STATICVARIABLES><TDL><TDLMESSAGE><COLLECTION NAME="` + id + `" ISMODIFY="No" ISFIXED="No" ISINITIALIZE="No" ISOPTION="No" ISINTERNAL="No"><TYPE>` + object + `</TYPE><FETCH>` + strings.Join(fields, ", ") + `</FETCH>`)
	for i := range filters {
		b.WriteString(fmt.Sprintf("<FILTERS>AristoFilter%d</FILTERS>", i+1))
	}
	b.WriteString(`</COLLECTION>`)
	for i, f := range filters {
		b.WriteString(fmt.Sprintf(`<SYSTEM TYPE="Formulae" NAME="AristoFilter%d">%s</SYSTEM>`, i+1, f))
	}
	b.WriteString(`</TDLMESSAGE></TDL></DESC></BODY></ENVELOPE>`)
	return b.String()
}

// Import saves the parts in Tally, in order.
func (t *Tally) Import(ctx context.Context, company string, parts []Part) ([]ImportResult, error) {
	if len(parts) == 0 || len(parts) > 5 {
		return nil, errors.New("nothing to save")
	}
	for _, p := range parts {
		if err := checkPart(p); err != nil {
			return nil, err
		}
	}
	results := []ImportResult{}
	for _, p := range parts {
		report, dups := "Vouchers", "@@DUPMODIFY"
		if p.Kind == "masters" {
			report, dups = "All Masters", "@@DUPIGNORECOMBINE"
		}
		text, err := t.post(ctx, `<ENVELOPE><HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER><BODY><IMPORTDATA><REQUESTDESC><REPORTNAME>`+report+`</REPORTNAME><STATICVARIABLES><SVCURRENTCOMPANY>`+
			escape(company)+`</SVCURRENTCOMPANY><IMPORTDUPS>`+dups+`</IMPORTDUPS></STATICVARIABLES></REQUESTDESC><REQUESTDATA>`+p.XML+`</REQUESTDATA></IMPORTDATA></BODY></ENVELOPE>`, 2*time.Minute)
		if err != nil {
			return nil, err
		}
		r, err := readImport(text)
		if err != nil {
			return nil, err
		}
		results = append(results, r)
	}
	return results, nil
}

var allowed = map[string]map[string]bool{
	"masters": {"GROUP": true, "LEDGER": true, "UNIT": true, "STOCKITEM": true, "STOCKGROUP": true, "VOUCHERTYPE": true},
	"voucher": {"VOUCHER": true},
}

var illegalRef = regexp.MustCompile(`&#(?:0*(?:[0-8]|1[124-9]|2\d|3[01])|x0*(?:[0-8bBcCeEfF]|1[0-9a-fA-F]));`)

// checkPart makes sure a part only creates or changes what Aristo is meant to: never a delete, a report or a setting.
func checkPart(p Part) error {
	bad := errors.New("this version of the connector does not save that")
	kinds := allowed[p.Kind]
	if kinds == nil {
		return bad
	}
	d := xml.NewDecoder(strings.NewReader("<R>" + illegalRef.ReplaceAllString(p.XML, "") + "</R>"))
	depth, records := 0, 0
	for {
		tok, err := d.Token()
		if err == io.EOF {
			break
		}
		if err != nil {
			return bad
		}
		switch e := tok.(type) {
		case xml.StartElement:
			depth++
			if depth == 2 && e.Name.Local != "TALLYMESSAGE" {
				return bad
			}
			if depth == 3 {
				records++
				if !kinds[e.Name.Local] {
					return bad
				}
			}
			for _, a := range e.Attr {
				if strings.EqualFold(a.Name.Local, "ACTION") && (depth != 3 || !(a.Value == "Create" || a.Value == "Cancel" && p.Kind == "voucher")) {
					return bad
				}
			}
			if depth > 1 && strings.EqualFold(e.Name.Local, "ISDELETED") {
				return bad
			}
		case xml.EndElement:
			depth--
		case xml.Directive, xml.ProcInst:
			return bad
		}
	}
	if records == 0 || p.Kind == "voucher" && records != 1 {
		return bad
	}
	return nil
}

func readImport(text string) (ImportResult, error) {
	r := ImportResult{LineErrors: []string{}}
	d := xml.NewDecoder(strings.NewReader(text))
	d.CharsetReader = passThrough
	d.Strict = false
	seen := false
	name := ""
	for {
		tok, err := d.Token()
		if err == io.EOF {
			break
		}
		if err != nil {
			return r, errors.New(refusal(text))
		}
		switch e := tok.(type) {
		case xml.StartElement:
			name = strings.ToUpper(e.Name.Local)
		case xml.EndElement:
			name = ""
		case xml.CharData:
			value := strings.TrimSpace(string(e))
			if value == "" {
				continue
			}
			if name == "LINEERROR" {
				if len(r.LineErrors) < 50 {
					r.LineErrors = append(r.LineErrors, cut(value, 1000))
				}
				continue
			}
			field := map[string]*int{"CREATED": &r.Created, "ALTERED": &r.Altered, "CANCELLED": &r.Cancelled, "COMBINED": &r.Combined, "IGNORED": &r.Ignored,
				"ERRORS": &r.Errors, "EXCEPTIONS": &r.Exceptions, "LASTVCHID": &r.LastVoucherID}[name]
			if field == nil {
				continue
			}
			if n, err := strconv.Atoi(value); err == nil && n >= 0 {
				*field = n
				seen = true
			}
		}
	}
	if !seen && len(r.LineErrors) == 0 {
		return r, errors.New(refusal(text))
	}
	if !seen {
		r.Errors = len(r.LineErrors)
	}
	return r, nil
}

// refusal turns an answer that is not data into words for the user.
func refusal(text string) string {
	plain := strings.Join(strings.Fields(regexp.MustCompile(`<[^>]*>`).ReplaceAllString(text, " ")), " ")
	if plain == "" {
		return "Tally gave an empty answer"
	}
	return "Tally answered: " + cut(plain, 300)
}

func unmarshal(text string, v any) error {
	d := xml.NewDecoder(strings.NewReader(text))
	d.CharsetReader = passThrough
	d.Strict = false
	return d.Decode(v)
}

// passThrough: the text is already decoded, whatever its XML declaration says.
func passThrough(_ string, r io.Reader) (io.Reader, error) { return r, nil }

func escape(s string) string {
	var b bytes.Buffer
	_ = xml.EscapeText(&b, []byte(s))
	return b.String()
}

func cut(s string, n int) string {
	if utf8.RuneCountInString(s) <= n {
		return s
	}
	return string([]rune(s)[:n])
}

// Tally reads and writes other scripts and the rupee sign only in UTF-16.
func encodeUTF16(s string) []byte {
	u := utf16.Encode([]rune(s))
	out := make([]byte, 2+2*len(u))
	out[0], out[1] = 0xFF, 0xFE
	for i, c := range u {
		binary.LittleEndian.PutUint16(out[2+2*i:], c)
	}
	return out
}

func decode(b []byte) string {
	order := binary.ByteOrder(nil)
	switch {
	case len(b) >= 2 && b[0] == 0xFF && b[1] == 0xFE:
		order, b = binary.LittleEndian, b[2:]
	case len(b) >= 2 && b[0] == 0xFE && b[1] == 0xFF:
		order, b = binary.BigEndian, b[2:]
	case len(b) >= 4 && b[0] == '<' && b[1] == 0:
		order = binary.LittleEndian
	case len(b) >= 3 && b[0] == 0xEF && b[1] == 0xBB && b[2] == 0xBF:
		b = b[3:]
	}
	if order == nil {
		if utf8.Valid(b) {
			return string(b)
		}
		// Older Tally versions answer in the Windows code page.
		r := make([]rune, len(b))
		for i, c := range b {
			r[i] = rune(c)
		}
		return string(r)
	}
	var out strings.Builder
	out.Grow(len(b) / 2)
	for i := 0; i+1 < len(b); i += 2 {
		c := rune(order.Uint16(b[i:]))
		if utf16.IsSurrogate(c) && i+3 < len(b) {
			if r := utf16.DecodeRune(c, rune(order.Uint16(b[i+2:]))); r != utf8.RuneError {
				c = r
				i += 2
			}
		}
		out.WriteRune(c)
	}
	return out.String()
}

// cleanXML drops characters XML does not allow; Tally writes "&#4;" before some built-in names.
func cleanXML(s string) string {
	s = strings.Map(func(r rune) rune {
		if r < 0x20 && r != '\t' && r != '\n' && r != '\r' || r == 0xFFFE || r == 0xFFFF {
			return -1
		}
		return r
	}, s)
	return illegalRef.ReplaceAllString(s, "")
}
