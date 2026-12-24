package main

import (
	"encoding/base64"
	"encoding/json"
	"os"
	"path/filepath"
	"sync"
)

// Saved is what the connector remembers. The token is encrypted for this Windows user.
type Saved struct {
	Server   string `json:"-"`
	Token    string `json:"-"`
	Sealed   string `json:"token"`
	Business string `json:"business"`
	Port     int    `json:"port"`
}

// Config keeps Saved in a file in the user's own folder.
type Config struct {
	mu    sync.Mutex
	path  string
	saved Saved
}

func loadConfig(dir, server string) *Config {
	c := &Config{path: filepath.Join(dir, "config.json")}
	if raw, err := os.ReadFile(c.path); err == nil {
		_ = json.Unmarshal(raw, &c.saved)
	}
	if sealed, err := base64.StdEncoding.DecodeString(c.saved.Sealed); err == nil && len(sealed) > 0 {
		if plain, err := unprotect(sealed); err == nil {
			c.saved.Token = string(plain)
		}
	}
	if c.saved.Port < 1 || c.saved.Port > 65535 {
		c.saved.Port = 9000
	}
	c.saved.Server = server
	return c
}

// Get is a copy of what is saved.
func (c *Config) Get() Saved {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.saved
}

// Pair keeps the token of a new connection.
func (c *Config) Pair(token, business string) error {
	sealed, err := protect([]byte(token))
	if err != nil {
		return err
	}
	return c.change(func(s *Saved) {
		s.Token, s.Sealed, s.Business = token, base64.StdEncoding.EncodeToString(sealed), business
	})
}

// Forget drops the connection.
func (c *Config) Forget() {
	if err := c.change(func(s *Saved) { s.Token, s.Sealed, s.Business = "", "", "" }); err != nil {
		logf("config: %v", err)
	}
}

// SetPort changes the port Tally listens on.
func (c *Config) SetPort(port int) error {
	return c.change(func(s *Saved) { s.Port = port })
}

func (c *Config) change(do func(*Saved)) error {
	c.mu.Lock()
	defer c.mu.Unlock()
	do(&c.saved)
	raw, err := json.MarshalIndent(c.saved, "", "  ")
	if err != nil {
		return err
	}
	tmp := c.path + ".new"
	if err := os.WriteFile(tmp, raw, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, c.path)
}
