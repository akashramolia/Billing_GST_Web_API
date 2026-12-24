package main

import (
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// errUnpaired means Aristo no longer accepts this connector: the user disconnected or moved to another PC.
var errUnpaired = errors.New("Aristo no longer knows this connector. Get a new code on the Tally sync page")

// refused is an answer of Aristo that trying again does not change.
type refused struct{ message string }

func (e refused) Error() string { return e.message }

// Aristo is the connector API of the Aristo server.
type Aristo struct {
	base  string
	token string
	http  *http.Client
}

func newAristo(base, token string) *Aristo {
	return &Aristo{base: strings.TrimRight(base, "/") + "/tally-connector/", token: token, http: &http.Client{
		Timeout: 5 * time.Minute,
		// The token must not follow a redirect to another address.
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}}
}

// checkServer refuses a server address that would send the books unencrypted.
func checkServer(base string) error {
	u, err := url.Parse(base)
	if err != nil || u.Host == "" {
		return errors.New("wrong server address")
	}
	if u.Scheme != "https" && u.Hostname() != "127.0.0.1" && u.Hostname() != "localhost" {
		return errors.New("the server address must start with https://")
	}
	return nil
}

func (a *Aristo) send(ctx context.Context, path, contentType string, body io.Reader, out any) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, a.base+path, body)
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", contentType)
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "AristoTallyConnector/"+version)
	if a.token != "" {
		req.Header.Set("Authorization", "Bearer "+a.token)
	}
	res, err := a.http.Do(req)
	if err != nil {
		return errors.New("Aristo cannot be reached. Check the internet connection")
	}
	defer res.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(res.Body, 32<<20))
	if err != nil {
		return errors.New("Aristo cannot be reached. Check the internet connection")
	}
	var answer struct {
		Data    json.RawMessage `json:"data"`
		Message string          `json:"message"`
	}
	bad := json.Unmarshal(raw, &answer)
	switch {
	case res.StatusCode == http.StatusUnauthorized && a.token != "":
		return errUnpaired
	case res.StatusCode >= 500 || res.StatusCode == http.StatusTooManyRequests:
		return fmt.Errorf("Aristo is busy (%d). Trying again shortly", res.StatusCode)
	case res.StatusCode >= 300:
		if answer.Message == "" {
			answer.Message = fmt.Sprintf("Aristo answered %d", res.StatusCode)
		}
		return refused{answer.Message}
	case bad != nil:
		return errors.New("Aristo gave an answer that could not be read")
	}
	if out == nil {
		return nil
	}
	return json.Unmarshal(answer.Data, out)
}

func (a *Aristo) json(ctx context.Context, path string, in, out any) error {
	body, err := json.Marshal(in)
	if err != nil {
		return err
	}
	return a.send(ctx, path, "application/json", bytes.NewReader(body), out)
}

// Pair trades the code from the Tally sync page for a token.
func (a *Aristo) Pair(ctx context.Context, code, device string) (token, company string, err error) {
	var out struct {
		Token   string `json:"token"`
		Company string `json:"company"`
	}
	err = a.json(ctx, "pair", map[string]string{"code": code, "device": cut(device, 100), "version": version}, &out)
	return out.Token, out.Company, err
}

// Poll is what Aristo wants next.
type Poll struct {
	Status  string `json:"status"`
	Wait    int    `json:"wait"`
	Company string `json:"company"`
	Problem string `json:"problem"`
	Tasks   []Task `json:"tasks"`
}

func (a *Aristo) Poll(ctx context.Context, tallyRuns bool, companies []Company) (Poll, error) {
	if companies == nil {
		companies = []Company{}
	}
	var out Poll
	err := a.json(ctx, "poll", map[string]any{"version": version, "tally": tallyRuns, "companies": companies}, &out)
	return out, err
}

// Exported hands over what was read from Tally.
func (a *Aristo) Exported(ctx context.Context, id int64, text string) error {
	var packed bytes.Buffer
	z := gzip.NewWriter(&packed)
	if _, err := io.WriteString(z, text); err != nil {
		return err
	}
	if err := z.Close(); err != nil {
		return err
	}
	return a.result(ctx, id, "application/gzip", packed.Bytes())
}

// Imported hands over Tally's answers to what was saved.
func (a *Aristo) Imported(ctx context.Context, id int64, parts []ImportResult) error {
	body, err := json.Marshal(map[string]any{"parts": parts})
	if err != nil {
		return err
	}
	return a.result(ctx, id, "application/json", body)
}

// Failed says why a task could not be done.
func (a *Aristo) Failed(ctx context.Context, id int64, reason error) error {
	body, err := json.Marshal(map[string]string{"error": cut(reason.Error(), 1000)})
	if err != nil {
		return err
	}
	return a.result(ctx, id, "application/json", body)
}

// result is sent again after a lost connection: work that Tally already did should not be done twice.
func (a *Aristo) result(ctx context.Context, id int64, contentType string, body []byte) error {
	var err error
	for wait := 2 * time.Second; wait <= 32*time.Second; wait *= 2 {
		err = a.send(ctx, fmt.Sprintf("tasks/%d/result", id), contentType, bytes.NewReader(body), nil)
		var no refused
		if err == nil || errors.Is(err, errUnpaired) || errors.As(err, &no) {
			return err
		}
		if !sleep(ctx, wait) {
			return ctx.Err()
		}
	}
	return err
}

func sleep(ctx context.Context, d time.Duration) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-t.C:
		return true
	}
}
