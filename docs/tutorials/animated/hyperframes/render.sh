#!/bin/sh
# The animated version of a tutorial journey, drawn with HyperFrames to the voice video.py made.
#   sh render.sh <flow folder> <journey> [portrait]
#   sh render.sh ../../forward-to-draft admin-whatsapp            → video/admin-whatsapp-animated.mp4        (16:9)
#   sh render.sh ../../forward-to-draft admin-whatsapp portrait   → video/admin-whatsapp-animated-9x16.mp4   (TikTok, Reels, WhatsApp)
# First: python3 docs/tutorials/video.py <flow folder> <journey>   (the voice, the music and the timing).
# Needs: npm install (once), ffmpeg. The first render downloads HyperFrames' own chrome-headless-shell.
set -e
FLOW="$(cd "$1" && pwd)"; JOURNEY="$2"; FORMAT="${3:-landscape}"
cd "$(dirname "$0")"
[ -d node_modules ] || npm install --no-audit --no-fund
export CI=1 HYPERFRAMES_TELEMETRY=0
FLOW="$FLOW" JOURNEY="$JOURNEY" FORMAT="$FORMAT" node build.mjs
mkdir -p out
./node_modules/.bin/hyperframes render -o out/raw.mp4 -f 30 -q high -w 4 < /dev/null
SUFFIX=""; [ "$FORMAT" = "portrait" ] && SUFFIX="-9x16"
OUT="$FLOW/video/$JOURNEY-animated$SUFFIX.mp4"
TOTAL=$(node -e "console.log(JSON.parse(require('fs').readFileSync('$FLOW/video/$JOURNEY.timeline.json')).total)")
# The picture is HyperFrames'; the sound is laid on again from the slideshow so both versions carry the very same track.
ffmpeg -y -loglevel error -i out/raw.mp4 -i assets/audio.m4a -map 0:v:0 -map 1:a:0 -t "$TOTAL" \
  -c:v libx264 -preset medium -crf 18 -pix_fmt yuv420p -r 30 -c:a aac -b:a 160k -movflags +faststart "$OUT"
echo "$OUT  $(ffprobe -v error -show_entries format=duration,size -of csv=p=0 "$OUT")"
