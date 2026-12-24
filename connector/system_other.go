//go:build !windows

package main

import (
	"fmt"
	"os"
	"path/filepath"
)

// The connector is a Windows program; this lets it be built and tested elsewhere.

func homeDir() string {
	base, _ := os.UserConfigDir()
	return filepath.Join(base, "aristo-tally-connector")
}

func install(string)     {}
func autostart(bool)     {}
func openBrowser(string) {}

func fail(text string) {
	fmt.Fprintln(os.Stderr, text)
	os.Exit(1)
}

func protect(b []byte) ([]byte, error)   { return b, nil }
func unprotect(b []byte) ([]byte, error) { return b, nil }
