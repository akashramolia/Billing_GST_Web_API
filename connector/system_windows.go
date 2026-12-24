package main

import (
	"io"
	"os"
	"path/filepath"
	"strings"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

const (
	runKey  = `Software\Microsoft\Windows\CurrentVersion\Run`
	runName = "AristoTallyConnector"
	exeName = "AristoTallyConnector.exe"
)

func homeDir() string {
	base := os.Getenv("LOCALAPPDATA")
	if base == "" {
		base, _ = os.UserConfigDir()
	}
	return filepath.Join(base, "Aristo", "TallyConnector")
}

// install keeps a copy of the program in the user's own folder, so it still starts when the download is deleted.
func install(dir string) {
	self, err := os.Executable()
	target := filepath.Join(dir, exeName)
	if err != nil || strings.EqualFold(self, target) {
		return
	}
	in, err := os.Open(self)
	if err != nil {
		logf("install: %v", err)
		return
	}
	defer in.Close()
	tmp := target + ".new"
	out, err := os.Create(tmp)
	if err != nil {
		logf("install: %v", err)
		return
	}
	_, err = io.Copy(out, in)
	if closed := out.Close(); err == nil {
		err = closed
	}
	if err == nil {
		err = os.Rename(tmp, target)
	}
	if err != nil {
		logf("install: %v", err)
	}
}

// autostart starts the connector with Windows, for this user only.
func autostart(on bool) {
	k, _, err := registry.CreateKey(registry.CURRENT_USER, runKey, registry.SET_VALUE)
	if err != nil {
		logf("autostart: %v", err)
		return
	}
	defer k.Close()
	if !on {
		_ = k.DeleteValue(runName)
		return
	}
	target := filepath.Join(homeDir(), exeName)
	if _, err := os.Stat(target); err != nil {
		if target, err = os.Executable(); err != nil {
			return
		}
	}
	if err := k.SetStringValue(runName, `"`+target+`" -background`); err != nil {
		logf("autostart: %v", err)
	}
}

func openBrowser(url string) {
	verb, _ := windows.UTF16PtrFromString("open")
	target, err := windows.UTF16PtrFromString(url)
	if err == nil {
		err = windows.ShellExecute(0, verb, target, nil, nil, windows.SW_SHOWNORMAL)
	}
	if err != nil {
		logf("browser: %v", err)
	}
}

func fail(text string) {
	title, _ := windows.UTF16PtrFromString("Aristo Tally Connector")
	message, err := windows.UTF16PtrFromString(text)
	if err == nil {
		_, _ = windows.MessageBox(0, message, title, windows.MB_ICONERROR)
	}
	os.Exit(1)
}

func blob(b []byte) *windows.DataBlob {
	if len(b) == 0 {
		return &windows.DataBlob{}
	}
	return &windows.DataBlob{Size: uint32(len(b)), Data: &b[0]}
}

func take(b windows.DataBlob) []byte {
	defer windows.LocalFree(windows.Handle(unsafe.Pointer(b.Data))) //nolint:errcheck
	return append([]byte(nil), unsafe.Slice(b.Data, b.Size)...)
}

// protect encrypts for this Windows user, so a copied settings file is of no use on another PC.
func protect(b []byte) ([]byte, error) {
	var out windows.DataBlob
	if err := windows.CryptProtectData(blob(b), nil, nil, 0, nil, windows.CRYPTPROTECT_UI_FORBIDDEN, &out); err != nil {
		return nil, err
	}
	return take(out), nil
}

func unprotect(b []byte) ([]byte, error) {
	var out windows.DataBlob
	if err := windows.CryptUnprotectData(blob(b), nil, nil, 0, nil, windows.CRYPTPROTECT_UI_FORBIDDEN, &out); err != nil {
		return nil, err
	}
	return take(out), nil
}
