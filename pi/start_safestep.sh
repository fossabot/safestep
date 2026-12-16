#!/bin/bash

#!/bin/bash

# SafeStep detection startup configuration

PROJECT_DIR="$HOME/SafeStepAI"
ALARM_LOG="$PROJECT_DIR/alarm_player.log"

# Dashboard Raspberry Pi (fixed IP)
DASHBOARD_HOST="172.16.1.128"
export SAFESTEP_URL="http://${DASHBOARD_HOST}:8080/api/event.php"

# Unique device ID for this detection Raspberry Pi
export SAFESTEP_DEVICE="${SAFESTEP_DEVICE:-pi-01}"

KEY_DIR="$HOME/.config/safestep"
KEY_FILE="$KEY_DIR/api_key"

# --- API key reset ---
if [ "$1" = "--reset-key" ]; then
    rm -f "$KEY_FILE"
    unset SAFESTEP_API_KEY
    echo "Saved API key deleted."
fi

# --- Load API key ---
if [ -f "$KEY_FILE" ] && [ "$(stat -c %a "$KEY_FILE")" != "600" ]; then
    chmod 600 "$KEY_FILE"
fi

if [ -z "$SAFESTEP_API_KEY" ] && [ -f "$KEY_FILE" ]; then
    SAFESTEP_API_KEY=$(tr -d '[:space:]' < "$KEY_FILE")
    echo "API key loaded from $KEY_FILE"
fi

if [ -z "$SAFESTEP_API_KEY" ]; then
    if [ ! -t 0 ]; then
        echo "ERROR: API key is not saved. Run this script manually first."
        exit 1
    fi

    read -r -s -p "API key: " SAFESTEP_API_KEY
    echo

    read -r -p "Save the API key? [y/N]: " SAVE_KEY

    if [[ "$SAVE_KEY" =~ ^[Yy]$ ]]; then
        mkdir -p "$KEY_DIR"
        chmod 700 "$KEY_DIR"
        ( umask 077; printf '%s\n' "$SAFESTEP_API_KEY" > "$KEY_FILE" )
        chmod 600 "$KEY_FILE"
        echo "API key saved."
    fi
fi

export SAFESTEP_API_KEY

# --- Device token (remote monitoring / settings). Optional: detection starts without it. ---
TOKEN_FILE="$KEY_DIR/device_token"

if [ "$1" = "--reset-token" ]; then
    rm -f "$TOKEN_FILE"
    unset SAFESTEP_DEVICE_TOKEN
    echo "Saved device token deleted."
fi

if [ -f "$TOKEN_FILE" ] && [ "$(stat -c %a "$TOKEN_FILE")" != "600" ]; then
    chmod 600 "$TOKEN_FILE"
fi

if [ -z "${SAFESTEP_DEVICE_TOKEN:-}" ] && [ -f "$TOKEN_FILE" ]; then
    SAFESTEP_DEVICE_TOKEN=$(tr -d '[:space:]' < "$TOKEN_FILE")
    echo "Device token loaded from $TOKEN_FILE"
fi

if [ -z "${SAFESTEP_DEVICE_TOKEN:-}" ] && [ -t 0 ]; then
    read -r -s -p "Device token (Enter to skip): " SAFESTEP_DEVICE_TOKEN
    echo
    if [ -n "$SAFESTEP_DEVICE_TOKEN" ]; then
        read -r -p "Save the device token? [y/N]: " SAVE_TOKEN
        if [[ "$SAVE_TOKEN" =~ ^[Yy]$ ]]; then
            mkdir -p "$KEY_DIR"
            chmod 700 "$KEY_DIR"
            ( umask 077; printf '%s\n' "$SAFESTEP_DEVICE_TOKEN" > "$TOKEN_FILE" )
            chmod 600 "$TOKEN_FILE"
            echo "Device token saved."
        fi
    fi
fi

export SAFESTEP_DEVICE_TOKEN="${SAFESTEP_DEVICE_TOKEN:-}"

# --- Check dashboard API connection ---
# Detection and the alarm must not depend on the network, so an unreachable dashboard only
# produces a warning. Events are saved in a local queue (events_queue.jsonl in the project
# folder) and are sent automatically when the dashboard can be reached again.
CODE=$(curl -sS -o /dev/null -m 5 -w "%{http_code}" "$SAFESTEP_URL")

if [ "$CODE" = "405" ]; then
    echo "Dashboard API reachable."
else
    echo "WARNING: Cannot reach the dashboard API (HTTP code: $CODE)."
    echo "         Check the dashboard Raspberry Pi and network connection."
    echo "         Detection and the alarm start anyway; events are queued and sent when it is reachable."
fi

# --- Start alarm player ---
mkdir -p "$PROJECT_DIR/alarm"

PLAYER_PID=""

# (No space before the file name: this script starts it with the full path, which a pattern
# ending in " alarm_player.py" would not match, so a second player would be started.)
if pgrep -f "python3.*alarm_player.py" > /dev/null; then
    echo "Alarm player is already running."
else
    python3 -u "$PROJECT_DIR/alarm_player.py" > "$ALARM_LOG" 2>&1 &
    PLAYER_PID=$!

    sleep 1

    if kill -0 "$PLAYER_PID" 2>/dev/null; then
        echo "Alarm player started."
    else
        echo "WARNING: Alarm player did not start."
        echo "See $ALARM_LOG"
        PLAYER_PID=""
    fi
fi

# --- Start device agent (heartbeat + remote settings) ---
# A failure here never stops detection: it only means no remote monitoring.
AGENT_PID=""
AGENT_LOG="$PROJECT_DIR/safestep_agent.log"

if [ -z "$SAFESTEP_DEVICE_TOKEN" ]; then
    echo "WARNING: no device token. Remote monitoring/settings are disabled (detection is not affected)."
elif pgrep -f "python3.*safestep_agent.py" > /dev/null; then
    echo "Device agent is already running."
else
    python3 -u "$PROJECT_DIR/safestep_agent.py" > "$AGENT_LOG" 2>&1 &
    AGENT_PID=$!
    sleep 1
    if kill -0 "$AGENT_PID" 2>/dev/null; then
        echo "Device agent started."
    else
        echo "WARNING: Device agent did not start. See $AGENT_LOG (detection is not affected)."
        AGENT_PID=""
    fi
fi

cleanup() {
    if [ -n "$PLAYER_PID" ]; then
        kill "$PLAYER_PID" 2>/dev/null
    fi
    if [ -n "$AGENT_PID" ]; then
        kill "$AGENT_PID" 2>/dev/null
    fi
}

trap cleanup EXIT

echo "Starting SafeStep detection..."

# --- Run detection in Docker ---
# -it removed for systemd compatibility

# The detection window in safestep_run.py (ACTIVE_START/ACTIVE_END) is judged with the
# container's local clock, so the container must run in Japan time (the image defaults to UTC).
# The image is pinned by digest: this is the exact image that `ultralytics/ultralytics:latest-arm64`
# resolved to on the device (checked with `docker image inspect ... RepoDigests`), so behavior is
# unchanged and a later upstream release cannot silently replace it. To use another image,
# export SAFESTEP_IMAGE before starting, e.g.
#   SAFESTEP_IMAGE=ultralytics/ultralytics:latest-arm64 ./start_safestep.sh
SAFESTEP_IMAGE="${SAFESTEP_IMAGE:-ultralytics/ultralytics@sha256:167ae810552a4b337164863df0b0181ae611b3b256328e0b26de23bf024e9cdb}"

docker run --rm \
  --device /dev/video0:/dev/video0 \
  -e TZ=Asia/Tokyo \
  -e SAFESTEP_URL \
  -e SAFESTEP_DEVICE \
  -e SAFESTEP_API_KEY \
  -v "$PROJECT_DIR":/workspace \
  -w /workspace \
  "$SAFESTEP_IMAGE" \
  python safestep_run.py
