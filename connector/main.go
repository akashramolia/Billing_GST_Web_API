// Aristo Tally Connector: a small program that runs next to Tally on a Windows PC. It asks Aristo what to do, reads from
// or saves in Tally over Tally's own XML port, and hands back the answer. All rules about the books live in Aristo.
package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

// version is set by the build.
var version = "dev"

const (
	defaultServer = "https://aristo.org.in/billing/api/v1"
	pageHost      = "127.0.0.1:47650"
)

func main() {
	background := flag.Bool("background", false, "start without opening the page (used when Windows starts)")
	server := flag.String("server", defaultServer, "address of the Aristo API")
	host := flag.String("page", pageHost, "address of the page on this PC")
	data := flag.String("data", "", "folder for settings and the log")
	flag.Parse()

	dir := *data
	if dir == "" {
		dir = homeDir()
	}
	if err := os.MkdirAll(dir, 0o700); err != nil {
		fail("The connector cannot write to " + dir)
	}
	startLog(filepath.Join(dir, "connector.log"))
	if err := checkServer(*server); err != nil {
		fail(err.Error())
	}

	listener, err := listen(*host)
	if err != nil && stopOther(*host) {
		listener, err = listen(*host)
	}
	if err != nil {
		// Already running: show its page.
		if !*background {
			openBrowser("http://" + *host + "/")
		}
		return
	}
	ctx, quit := context.WithCancel(context.Background())
	config := loadConfig(dir, *server)
	if *data == "" {
		install(dir)
		if config.Get().Token != "" {
			autostart(true)
		}
	}
	worker := newWorker(config)
	page := &http.Server{ReadHeaderTimeout: 10 * time.Second, Handler: newPage(worker, *host, func() { time.AfterFunc(time.Second, quit) })}
	go func() { _ = page.Serve(listener) }()
	go worker.Run(ctx)
	logf("started, version %s", version)
	if !*background {
		openBrowser("http://" + *host + "/")
	}
	<-ctx.Done()
	logf("stopped")
}

// stopOther ends a running connector of another version, so opening a new download replaces it. True when it has stopped.
func stopOther(host string) bool {
	client := &http.Client{Timeout: 3 * time.Second, Transport: &http.Transport{Proxy: nil, DisableKeepAlives: true}}
	res, err := client.Get("http://" + host + "/")
	if err != nil {
		return false
	}
	html, err := io.ReadAll(io.LimitReader(res.Body, 1<<20))
	res.Body.Close()
	key := regexp.MustCompile(`const key = '([0-9a-f]+)'`).FindSubmatch(html)
	if err != nil || key == nil {
		return false
	}
	ask := func(path string) (string, bool) {
		req, err := http.NewRequest(http.MethodPost, "http://"+host+path, strings.NewReader("{}"))
		if err != nil {
			return "", false
		}
		req.Header.Set("X-Key", string(key[1]))
		res, err := client.Do(req)
		if err != nil {
			return "", false
		}
		defer res.Body.Close()
		var answer struct {
			Status Status `json:"status"`
		}
		err = json.NewDecoder(res.Body).Decode(&answer)
		return answer.Status.Version, err == nil
	}
	if other, ok := ask("/status"); !ok || other == version {
		return false
	}
	if _, ok := ask("/quit"); !ok {
		return false
	}
	for range 20 {
		time.Sleep(250 * time.Millisecond)
		if l, err := listen(host); err == nil {
			l.Close()
			return true
		}
	}
	return false
}

func deviceName() string {
	name, err := os.Hostname()
	if err != nil || name == "" {
		return "PC"
	}
	return name
}

// startLog keeps a short log for support: starts, stops and errors only.
func startLog(path string) {
	if info, err := os.Stat(path); err == nil && info.Size() > 1<<20 {
		_ = os.Rename(path, path+".old")
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600)
	if err == nil {
		log.SetOutput(f)
	}
}

func logf(format string, args ...any) { log.Print(cut(fmt.Sprintf(format, args...), 500)) }
