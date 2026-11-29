package ops

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"strconv"
	"time"
	"unsafe"
)

// A small RESP2 client for the key browser (kvbrowse.go): binary-safe,
// pipelined, and bounded. The reply of one command may not exceed
// respMaxReply bytes in all, so a GET of a huge value, or KEYS * on millions
// of keys from the console, fails cleanly instead of filling the agent's
// memory.

const respMaxReply = 32 << 20

// respValue is one reply: Kind is the RESP type byte ('+' status, '-' error,
// ':' integer, '$' bulk string, '*' array); Nil for a null bulk or array.
type respValue struct {
	Kind byte
	Str  []byte
	Int  int64
	Arr  []respValue
	Nil  bool
}

// respValueSize: what one reply element takes in memory, charged to the budget.
const respValueSize = int(unsafe.Sizeof(respValue{}))

func (v respValue) isError() bool { return v.Kind == '-' }

// err: the server's error as a Go error (nil for any other reply).
func (v respValue) err() error {
	if v.Kind == '-' {
		return errors.New(string(v.Str))
	}
	return nil
}

// text: a status, bulk or integer reply as a string.
func (v respValue) text() string {
	if v.Kind == ':' {
		return strconv.FormatInt(v.Int, 10)
	}
	return string(v.Str)
}

// integer: an integer reply, or a bulk holding one.
func (v respValue) integer() int64 {
	if v.Kind == ':' {
		return v.Int
	}
	n, _ := strconv.ParseInt(string(v.Str), 10, 64)
	return n
}

type respConn struct {
	c net.Conn
	r *bufio.Reader
}

func newRespConn(c net.Conn) *respConn {
	return &respConn{c: c, r: bufio.NewReaderSize(c, 64<<10)}
}

func (rc *respConn) Close() error { return rc.c.Close() }

// cmd builds a command from strings and byte slices.
func cmd(args ...any) [][]byte {
	out := make([][]byte, 0, len(args))
	for _, a := range args {
		switch v := a.(type) {
		case []byte:
			out = append(out, v)
		case string:
			out = append(out, []byte(v))
		case int:
			out = append(out, []byte(strconv.Itoa(v)))
		case int64:
			out = append(out, []byte(strconv.FormatInt(v, 10)))
		case float64:
			out = append(out, []byte(strconv.FormatFloat(v, 'g', -1, 64)))
		default:
			out = append(out, []byte(fmt.Sprint(v)))
		}
	}
	return out
}

// Do sends one command and reads its reply. A server error is a reply
// (Kind '-'), not an error: the error is for the connection.
func (rc *respConn) Do(ctx context.Context, args [][]byte) (respValue, error) {
	out, err := rc.Pipeline(ctx, [][][]byte{args})
	if err != nil {
		return respValue{}, err
	}
	return out[0], nil
}

// Pipeline sends the commands at once and reads their replies in order.
func (rc *respConn) Pipeline(ctx context.Context, cmds [][][]byte) ([]respValue, error) {
	if d, ok := ctx.Deadline(); ok {
		_ = rc.c.SetDeadline(d)
	} else {
		_ = rc.c.SetDeadline(time.Now().Add(60 * time.Second))
	}
	w := bufio.NewWriterSize(rc.c, 64<<10)
	for _, args := range cmds {
		fmt.Fprintf(w, "*%d\r\n", len(args))
		for _, a := range args {
			fmt.Fprintf(w, "$%d\r\n", len(a))
			_, _ = w.Write(a)
			_, _ = w.WriteString("\r\n")
		}
	}
	if err := w.Flush(); err != nil {
		return nil, err
	}
	out := make([]respValue, 0, len(cmds))
	for range cmds {
		budget := respMaxReply
		v, err := rc.read(&budget, 0)
		if err != nil {
			return nil, err
		}
		out = append(out, v)
	}
	return out, nil
}

var errReplyTooLarge = fmt.Errorf("the reply is larger than %d MB: ask for less (SCAN, GETRANGE, LRANGE with a range)", respMaxReply>>20)

func (rc *respConn) read(budget *int, depth int) (respValue, error) {
	if depth > 32 {
		return respValue{}, errors.New("reply nested too deep")
	}
	line, err := rc.line(budget)
	if err != nil {
		return respValue{}, err
	}
	if len(line) == 0 {
		return respValue{}, errors.New("empty reply line")
	}
	kind, rest := line[0], line[1:]
	switch kind {
	case '+', '-':
		return respValue{Kind: kind, Str: rest}, nil
	case ':':
		n, err := strconv.ParseInt(string(rest), 10, 64)
		if err != nil {
			return respValue{}, fmt.Errorf("bad integer reply %q", rest)
		}
		return respValue{Kind: ':', Int: n}, nil
	case '$':
		n, err := strconv.Atoi(string(rest))
		if err != nil {
			return respValue{}, fmt.Errorf("bad bulk length %q", rest)
		}
		if n < 0 {
			return respValue{Kind: '$', Nil: true}, nil
		}
		// Compared before any arithmetic: a server (another one, in a
		// migration) may announce any length, and n+2 must not overflow.
		if n > *budget-2 {
			return respValue{}, errReplyTooLarge
		}
		*budget -= n + 2
		buf := make([]byte, n+2)
		if _, err := io.ReadFull(rc.r, buf); err != nil {
			return respValue{}, err
		}
		return respValue{Kind: '$', Str: buf[:n]}, nil
	case '*':
		n, err := strconv.Atoi(string(rest))
		if err != nil {
			return respValue{}, fmt.Errorf("bad array length %q", rest)
		}
		if n < 0 {
			return respValue{Kind: '*', Nil: true}, nil
		}
		// Each element costs its place in memory, even an empty one: a million
		// short keys are a million respValues, far more than their bytes.
		if n > *budget/respValueSize {
			return respValue{}, errReplyTooLarge
		}
		*budget -= n * respValueSize
		arr := make([]respValue, 0, min(n, 1024))
		for i := 0; i < n; i++ {
			v, err := rc.read(budget, depth+1)
			if err != nil {
				return respValue{}, err
			}
			arr = append(arr, v)
		}
		return respValue{Kind: '*', Arr: arr}, nil
	default:
		return respValue{}, fmt.Errorf("unexpected reply type %q", kind)
	}
}

// line reads up to CRLF (without it), charged to the budget.
func (rc *respConn) line(budget *int) ([]byte, error) {
	var out []byte
	for {
		chunk, err := rc.r.ReadSlice('\n')
		out = append(out, chunk...)
		if *budget -= len(chunk); *budget < 0 {
			return nil, errReplyTooLarge
		}
		if err == nil {
			break
		}
		if !errors.Is(err, bufio.ErrBufferFull) {
			return nil, err
		}
	}
	if len(out) < 2 || out[len(out)-2] != '\r' {
		return nil, errors.New("reply line without CRLF")
	}
	return out[:len(out)-2], nil
}
