import json
import os
import threading
import time
import urllib.error
import urllib.request
from collections import Counter
from datetime import datetime, timedelta, timezone

URL = os.environ.get("SAFESTEP_URL", "")
API_KEY = os.environ.get("SAFESTEP_API_KEY", "")
DEVICE_NAME = os.environ.get("SAFESTEP_DEVICE", "pi-01")
UTC_OFFSET_HOURS = int(os.environ.get("SAFESTEP_UTC_OFFSET", "9"))
TIMEOUT_SEC = 3

LOCAL_TZ = timezone(timedelta(hours=UTC_OFFSET_HOURS))

# --- Delivery queue -------------------------------------------------------------------------
# Events are saved to a file first and sent by a background thread, so they are not lost when the
# dashboard is unreachable: delivery is retried until it succeeds, also after a restart.
# The file lives next to this script (the project folder, which is mounted from the host).
QUEUE_PATH = os.environ.get("SAFESTEP_QUEUE_PATH") or os.path.join(
    os.path.dirname(os.path.abspath(__file__)), "events_queue.jsonl"
)
# When the queue is full the oldest events are dropped, so a long outage cannot fill the disk.
QUEUE_MAX = int(os.environ.get("SAFESTEP_QUEUE_MAX", "5000"))
# Wait between attempts while the dashboard is unreachable: doubles from MIN up to MAX.
RETRY_MIN_SEC = float(os.environ.get("SAFESTEP_RETRY_MIN_SEC", "5"))
RETRY_MAX_SEC = float(os.environ.get("SAFESTEP_RETRY_MAX_SEC", "60"))
# Delivering a large backlog: remove sent events from the file in batches instead of one by one.
BATCH_THRESHOLD = 100
BATCH_SIZE = 25

OK, RETRY, DROP = "ok", "retry", "drop"

_file_lock = threading.Lock()
_start_lock = threading.Lock()
_wake = threading.Event()
_sender_started = False


def _build_payload(track_id, direction, is_reverse):
    return {
        "device_name": DEVICE_NAME,
        # The time of detection (not of delivery), so late delivery keeps the real time.
        "occurred_at": datetime.now(LOCAL_TZ).strftime("%Y-%m-%d %H:%M:%S"),
        "track_id": int(track_id),
        "direction": direction,
        "is_reverse": 1 if is_reverse else 0,
    }


def _post(payload):
    """One delivery attempt. Returns OK, RETRY (try again later) or DROP (can never succeed)."""
    if not URL or not API_KEY:
        print("SafeStep: SAFESTEP_URL / SAFESTEP_API_KEY is not set")
        return RETRY

    data = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(
        URL,
        data=data,
        method="POST",
        headers={"Content-Type": "application/json", "X-API-Key": API_KEY},
    )

    try:
        with urllib.request.urlopen(req, timeout=TIMEOUT_SEC) as res:
            return OK if 200 <= res.status < 300 else RETRY
    except urllib.error.HTTPError as e:
        print(f"SafeStep: HTTP error {e.code}")
        # 400/422: the server rejected the event itself, so retrying cannot help.
        # Anything else (401/403 key problems, 5xx, ...) may be fixed later: keep the event.
        return DROP if e.code in (400, 422) else RETRY
    except Exception as e:
        print(f"SafeStep: send failed ({type(e).__name__})")
        return RETRY


def send_event(track_id, direction, is_reverse):
    """Send one event once, without queueing. Returns True on success, False on failure."""
    return _post(_build_payload(track_id, direction, is_reverse)) == OK


def _read_lines():
    try:
        with open(QUEUE_PATH, "r", encoding="utf-8") as f:
            return [line.rstrip("\n") for line in f if line.strip()]
    except FileNotFoundError:
        return []


def _write_lines(lines):
    """Replace the queue file atomically, so a power loss never leaves a half-written file."""
    tmp = QUEUE_PATH + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        for line in lines:
            f.write(line + "\n")
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, QUEUE_PATH)
    try:
        os.chmod(QUEUE_PATH, 0o666)  # the container runs as root; keep it editable from the host
    except OSError:
        pass


def enqueue_event(track_id, direction, is_reverse):
    """Save an event to the queue for delivery. Returns True if it was stored (never raises)."""
    try:
        line = json.dumps(_build_payload(track_id, direction, is_reverse), separators=(",", ":"))
        with _file_lock:
            lines = _read_lines()
            lines.append(line)
            if len(lines) > QUEUE_MAX:
                extra = len(lines) - QUEUE_MAX
                print(f"SafeStep: queue is full, dropping the {extra} oldest event(s)")
                lines = lines[extra:]
            _write_lines(lines)
    except Exception as e:
        print(f"SafeStep: could not queue the event ({type(e).__name__}: {e})")
        return False

    start_sender()
    _wake.set()
    return True


def _remove_sent(sent):
    """Remove events that were delivered (or dropped) from the front of the queue."""
    with _file_lock:
        current = _read_lines()
        if current[: len(sent)] == sent:
            _write_lines(current[len(sent):])
        else:
            # The queue was trimmed meanwhile (it was full). Remove exactly as many copies of each
            # sent line as were sent, so another event with identical content is never lost.
            to_remove = Counter(sent)
            kept = []
            for line in current:
                if to_remove[line] > 0:
                    to_remove[line] -= 1
                else:
                    kept.append(line)
            _write_lines(kept)


def _sender_loop():
    wait = RETRY_MIN_SEC
    while True:
        with _file_lock:
            lines = _read_lines()

        if not lines:
            _wake.wait(timeout=30)
            _wake.clear()
            wait = RETRY_MIN_SEC
            continue

        take = 1 if len(lines) <= BATCH_THRESHOLD else BATCH_SIZE
        done = 0
        failed = False
        for raw in lines[:take]:
            try:
                payload = json.loads(raw)
            except ValueError:
                print("SafeStep: dropping an unreadable queue entry")
                done += 1
                continue

            outcome = _post(payload)
            if outcome == RETRY:
                failed = True
                break
            if outcome == DROP:
                print(f"SafeStep: dropping an event the dashboard rejected ({raw})")
            done += 1

        if done:
            _remove_sent(lines[:done])

        if failed:
            left = len(lines) - done
            print(f"SafeStep: dashboard not reachable; {left} event(s) kept, retrying in {wait:g}s")
            time.sleep(wait)
            wait = min(wait * 2, RETRY_MAX_SEC)
        else:
            wait = RETRY_MIN_SEC


def start_sender():
    """Start the background sender (once). Also delivers events left over from an earlier run."""
    global _sender_started
    with _start_lock:
        if _sender_started:
            return
        _sender_started = True
    threading.Thread(target=_sender_loop, name="safestep-sender", daemon=True).start()


if __name__ == "__main__":
    ok = send_event(track_id=1, direction="UP", is_reverse=False)
    print("sent:", ok)
