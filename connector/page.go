package main

import (
	"crypto/rand"
	"crypto/subtle"
	_ "embed"
	"encoding/hex"
	"encoding/json"
	"net"
	"net/http"
	"strings"
)

//go:embed page.html
var pageHTML string

// Page is the small web page on this PC where the user types the code and sees the status.
type Page struct {
	worker *Worker
	host   string
	key    string
	quit   func()
}

func newPage(w *Worker, host string, quit func()) *Page {
	raw := make([]byte, 24)
	if _, err := rand.Read(raw); err != nil {
		panic(err)
	}
	return &Page{worker: w, host: host, key: hex.EncodeToString(raw), quit: quit}
}

// ServeHTTP answers only this PC's own page. A web site open in the same browser can neither read it (wrong Host after
// a DNS trick) nor press its buttons (it does not know the key).
func (p *Page) ServeHTTP(rw http.ResponseWriter, r *http.Request) {
	h := rw.Header()
	h.Set("Cache-Control", "no-store")
	h.Set("X-Content-Type-Options", "nosniff")
	h.Set("X-Frame-Options", "DENY")
	h.Set("Referrer-Policy", "no-referrer")
	h.Set("Content-Security-Policy", "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'")
	if r.Host != p.host {
		http.Error(rw, "wrong address", http.StatusForbidden)
		return
	}
	if r.Method == http.MethodGet && r.URL.Path == "/" {
		h.Set("Content-Type", "text/html; charset=utf-8")
		_, _ = rw.Write([]byte(strings.ReplaceAll(pageHTML, "{{KEY}}", p.key)))
		return
	}
	if subtle.ConstantTimeCompare([]byte(r.Header.Get("X-Key")), []byte(p.key)) != 1 || r.Method != http.MethodPost {
		http.Error(rw, "not allowed", http.StatusForbidden)
		return
	}
	var in struct {
		Code string `json:"code"`
		Port int    `json:"port"`
	}
	_ = json.NewDecoder(http.MaxBytesReader(rw, r.Body, 4096)).Decode(&in)
	problem := ""
	switch r.URL.Path {
	case "/status":
	case "/pair":
		problem = p.pair(r, in.Code)
	case "/now":
		p.worker.Now()
	case "/port":
		if in.Port < 1 || in.Port > 65535 {
			problem = "Type a port number, usually 9000."
		} else if err := p.worker.config.SetPort(in.Port); err != nil {
			problem = "The port could not be saved."
		}
		p.worker.Now()
	case "/quit":
		autostart(false)
		p.quit()
	default:
		http.NotFound(rw, r)
		return
	}
	h.Set("Content-Type", "application/json")
	_ = json.NewEncoder(rw).Encode(map[string]any{"problem": problem, "status": p.worker.Status()})
}

func (p *Page) pair(r *http.Request, code string) string {
	saved := p.worker.config.Get()
	token, business, err := newAristo(saved.Server, "").Pair(r.Context(), code, deviceName())
	if err != nil {
		return strings.TrimSuffix(err.Error(), ".") + "."
	}
	if err := p.worker.config.Pair(token, business); err != nil {
		logf("config: %v", err)
		return "The connection could not be saved on this PC."
	}
	autostart(true)
	p.worker.set(func(s *Status) { s.Problem = "" })
	p.worker.Now()
	return ""
}

// listen takes the page's port; it fails when the connector is already running.
func listen(host string) (net.Listener, error) { return net.Listen("tcp4", host) }
