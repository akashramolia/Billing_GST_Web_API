package main

import (
	"context"
	"errors"
	"sync"
	"time"
)

// Status is what the page on this PC shows.
type Status struct {
	Paired    bool     `json:"paired"`
	Business  string   `json:"business"`
	TallyOpen bool     `json:"tally_open"`
	Companies []string `json:"companies"`
	Sync      string   `json:"sync"`
	Company   string   `json:"company"`
	Problem   string   `json:"problem"`
	Working   string   `json:"working"`
	LastSeen  string   `json:"last_seen"`
	Version   string   `json:"version"`
	Port      int      `json:"port"`
}

// Worker does what Aristo asks, one thing at a time.
type Worker struct {
	mu     sync.Mutex
	config *Config
	status Status
	wake   chan struct{}
}

func newWorker(c *Config) *Worker {
	return &Worker{config: c, wake: make(chan struct{}, 1), status: Status{Version: version}}
}

// Status is a copy for the page.
func (w *Worker) Status() Status {
	w.mu.Lock()
	defer w.mu.Unlock()
	s := w.status
	saved := w.config.Get()
	s.Paired, s.Business, s.Port = saved.Token != "", saved.Business, saved.Port
	if s.Companies == nil {
		s.Companies = []string{}
	}
	return s
}

func (w *Worker) set(change func(*Status)) {
	w.mu.Lock()
	defer w.mu.Unlock()
	change(&w.status)
}

// Now makes the worker ask Aristo at once.
func (w *Worker) Now() {
	select {
	case w.wake <- struct{}{}:
	default:
	}
}

// Run works until the program ends.
func (w *Worker) Run(ctx context.Context) {
	backoff := 5 * time.Second
	for {
		wait := time.Hour
		if saved := w.config.Get(); saved.Token != "" {
			var err error
			wait, err = w.round(ctx, saved)
			var no refused
			switch {
			case err == nil:
				backoff = 5 * time.Second
			case errors.Is(err, errUnpaired):
				w.config.Forget()
				w.set(func(s *Status) { *s = Status{Version: version, Problem: err.Error() + "."} })
				wait = time.Hour
			case errors.As(err, &no):
				w.set(func(s *Status) { s.Problem = err.Error() })
				wait = 10 * time.Minute
			default:
				w.set(func(s *Status) { s.Problem = err.Error() + "." })
				wait = backoff
				backoff = min(backoff*2, 2*time.Minute)
			}
			if err != nil {
				logf("%v", err)
			}
		}
		timer := time.NewTimer(wait)
		select {
		case <-ctx.Done():
			timer.Stop()
			return
		case <-w.wake:
		case <-timer.C:
		}
		timer.Stop()
	}
}

func (w *Worker) round(ctx context.Context, saved Saved) (time.Duration, error) {
	tally := newTally(saved.Port)
	aristo := newAristo(saved.Server, saved.Token)
	companies, tallyErr := tally.Companies(ctx)
	names := []string{}
	for _, c := range companies {
		names = append(names, c.Name)
	}
	w.set(func(s *Status) { s.TallyOpen, s.Companies = tallyErr == nil, names })

	poll, err := aristo.Poll(ctx, tallyErr == nil, companies)
	if err != nil {
		return 0, err
	}
	w.set(func(s *Status) {
		s.Sync, s.Company, s.Problem, s.LastSeen = poll.Status, poll.Company, poll.Problem, time.Now().Format("02-01-2006 03:04 PM")
	})
	for _, task := range poll.Tasks {
		if err := w.do(ctx, tally, aristo, poll.Company, task); err != nil {
			return 0, err
		}
	}
	return time.Duration(max(1, min(poll.Wait, 600))) * time.Second, nil
}

func (w *Worker) do(ctx context.Context, tally *Tally, aristo *Aristo, company string, task Task) error {
	defer w.set(func(s *Status) { s.Working = "" })
	var failed error
	switch task.Op {
	case "export":
		w.set(func(s *Status) { s.Working = "Reading from Tally" })
		text, err := tally.Export(ctx, company, task)
		if err == nil {
			return done(aristo.Exported(ctx, task.ID, text))
		}
		failed = err
	case "import":
		w.set(func(s *Status) { s.Working = "Saving in Tally" })
		results, err := tally.Import(ctx, company, task.Parts)
		if err == nil {
			return done(aristo.Imported(ctx, task.ID, results))
		}
		failed = err
	default:
		failed = errors.New("this version of the connector does not know this step. Please install the new one")
	}
	logf("task %d: %v", task.ID, failed)
	return done(aristo.Failed(ctx, task.ID, failed))
}

// done: a result Aristo does not take (the user started over meanwhile) does not stop the next one.
func done(err error) error {
	var no refused
	if errors.As(err, &no) {
		logf("%v", err)
		return nil
	}
	return err
}
