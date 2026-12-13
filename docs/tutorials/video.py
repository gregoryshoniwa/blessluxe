#!/usr/bin/env python3
"""
Turns a flow's pictures into explainer videos: each frame held while its line is spoken, a soft
cross-fade between frames, a quiet instrumental underneath.

    python3 docs/tutorials/video.py docs/tutorials/forward-to-draft admin-whatsapp
    python3 docs/tutorials/video.py docs/tutorials/forward-to-draft            # every journey

Draw the pictures first (build.py). The voice is Google's text-to-speech and the music Google's
Lyria, both asked with GOOGLE_AI_API_KEY (the environment, or the project's .env) — each line
and the music are paid calls, so they are kept in <flow>/video/.cache and only made again when
their words change. Needs ffmpeg. Writes <flow>/video/<journey>.mp4 (1920x1080, the pictures as a slideshow)
and <journey>.timeline.json — the timing the animated version (animated/hyperframes/render.sh) is drawn to.

flow.json may set "voice" (a Google voice name), "music" (a GENRE and mood — always an original
instrumental, never an existing song), and for a quicker social video "lead" / "tail" (seconds of
quiet around a line), "seconds" (the least a step is held) and "music_volume". It always writes
<journey>.m4a (the soundtrack); the slideshow only where build.py drew the pictures.
"""
import base64, hashlib, json, os, re, subprocess, sys, urllib.request

API = 'https://generativelanguage.googleapis.com/v1beta/models/'
VOICE_MODEL = os.environ.get('TUTORIAL_VOICE_MODEL', 'gemini-3.8-flash-tts')
MUSIC_MODEL = os.environ.get('TUTORIAL_MUSIC_MODEL', 'lyria-3-clip-preview')
VOICE = 'Kore'
MUSIC = ('a quiet, warm, unhurried background bed for a how-to video: soft electric piano chords, a gentle log-drum bassline '
         'and light shakers at a relaxed tempo. Calm and friendly, it leaves room for a voice-over')
FADE = 0.5      # seconds two frames overlap
LEAD = 0.5      # quiet before a line starts
TAIL = 0.9      # quiet after it ends
MUSIC_VOLUME = 0.10


def key():
    k = os.environ.get('GOOGLE_AI_API_KEY')
    if not k:
        env = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '.env')
        for line in open(env):
            if line.startswith('GOOGLE_AI_API_KEY='): k = line.split('=', 1)[1].strip().strip('"\'')
    if not k: sys.exit('GOOGLE_AI_API_KEY is not set.')
    return k


def ask(model, body):
    """One call; the key travels in a header, never in the address."""
    req = urllib.request.Request(API + model + ':generateContent', data=json.dumps(body).encode(),
                                 headers={'x-goog-api-key': key(), 'Content-Type': 'application/json'})
    try:
        d = json.load(urllib.request.urlopen(req, timeout=240))
    except urllib.error.HTTPError as e:
        sys.exit(f'Google refused ({model}): ' + json.load(e).get('error', {}).get('message', str(e))[:400])
    for p in d['candidates'][0]['content']['parts']:
        if 'inlineData' in p: return base64.b64decode(p['inlineData']['data'])
    sys.exit(f'{model} answered without any sound.')


def spoken(text):
    """As it should be SAID: the name the way the owner chose it by ear, arrows as words."""
    text = re.sub(r'BLESSLUXE', 'Blessluxure', text, flags=re.I)
    return text.replace('→', ', then ').replace('“', '').replace('”', '')


def cached(cache, what, ext, make):
    path = os.path.join(cache, hashlib.sha1(what.encode()).hexdigest()[:16] + ext)
    if not os.path.exists(path):
        open(path, 'wb').write(make())
        print('  made', os.path.basename(path))
    return path


def seconds(path):
    out = subprocess.run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', path], capture_output=True, text=True)
    return float(out.stdout.strip())


def video(folder, flow, j):
    cache = os.path.join(folder, 'video', '.cache')
    os.makedirs(cache, exist_ok=True)
    voice = flow.get('voice', VOICE)
    # A flow may be quicker (social videos): less quiet around each line, and the music a little louder.
    lead, tail, volume = float(flow.get('lead', LEAD)), float(flow.get('tail', TAIL)), float(flow.get('music_volume', MUSIC_VOLUME))
    print(j['id'])

    frames, lines, holds = [], [], []
    for i, s in enumerate(j['steps']):
        frames.append(os.path.join(folder, 'frames', f'{j["id"]}-{i:02d}.png'))
        say = spoken(s.get('say', '')).strip()
        # ONLY the line goes to the voice. A direction in front of it ("Say warmly: …") is read ALOUD by this
        # model — the first video said the instruction before every line — and it takes no system instruction.
        wav = cached(cache, f'{VOICE_MODEL}|{voice}|plain|{say}', '.wav', lambda: ask(VOICE_MODEL, {
            'contents': [{'parts': [{'text': say}]}],
            'generationConfig': {'responseModalities': ['AUDIO'], 'speechConfig': {'voiceConfig': {'prebuiltVoiceConfig': {'voiceName': voice}}}},
        })) if say else None
        lines.append(wav)
        # A frame stays until its line is said — never cut off — and at least as long as the storyboard asks.
        if wav and seconds(wav) > len(say.split()) / 1.5 + 2:
            print(f'  CHECK step {i}: {seconds(wav):.1f}s for {len(say.split())} words — listen to it')
        holds.append(max(float(s.get('seconds', flow.get('seconds', 6))), (seconds(wav) + lead + tail) if wav else 0))

    music_words = flow.get('music', MUSIC)
    music = cached(cache, f'{MUSIC_MODEL}|{music_words}', '.mp3', lambda: ask(MUSIC_MODEL, {
        'contents': [{'parts': [{'text': f'An original instrumental with no vocals and no words: {music_words}. Never an existing song or a recognisable melody.'}]}],
        'generationConfig': {'responseModalities': ['AUDIO']},
    }))

    total = sum(holds)
    # The timing, for the animated version (animated/hyperframes): when each step starts and its line is said.
    at, steps = 0.0, []
    for i, s in enumerate(j['steps']):
        steps.append({**s, 'index': i, 'start': round(at, 3), 'hold': round(holds[i], 3), 'voice_start': round(at + lead, 3),
                      'voice_seconds': round(seconds(lines[i]), 3) if lines[i] else 0})
        at += holds[i]
    json.dump({'id': j['id'], 'who': j.get('who', ''), 'channel': j.get('channel', ''), 'flow_title': flow.get('title', ''), 'fps': 30, 'style': flow.get('style', ''), 'note': flow.get('note', ''),
               'total': round(total, 3), 'steps': steps}, open(os.path.join(folder, 'video', j['id'] + '.timeline.json'), 'w'), indent=1, ensure_ascii=False)

    # The soundtrack on its own — every line at its moment, over the music. The animated version uses it as it is.
    sound = os.path.join(folder, 'video', j['id'] + '.m4a')
    cmd, parts, mix, at, k = ['ffmpeg', '-y', '-loglevel', 'error'], [], [], 0.0, 0
    for i, w in enumerate(lines):
        if w:
            cmd += ['-i', w]
            parts.append(f'[{k}:a]aresample=48000,adelay={int((at + lead) * 1000)}:all=1[a{i}]')
            mix.append(f'[a{i}]')
            k += 1
        at += holds[i]
    cmd += ['-stream_loop', '-1', '-i', music]
    parts.append(f'[{k}:a]aresample=48000,volume={volume},afade=t=in:d=1.0,afade=t=out:st={total - 2.0:.3f}:d=2.0[m]')
    parts.append(''.join(mix) + f'[m]amix=inputs={len(mix) + 1}:normalize=0:duration=longest,alimiter=limit=0.95[a]')
    subprocess.run(cmd + ['-filter_complex', ';'.join(parts), '-map', '[a]', '-t', f'{total:.3f}', '-c:a', 'aac', '-b:a', '160k', sound], check=True)

    # The slideshow, only where the pictures were drawn (build.py). A flow made only to be animated has none.
    if not all(os.path.exists(f) for f in frames):
        print(f'  {sound}  ({total:.0f} s, sound and timing only — no pictures drawn)')
        return
    cmd = ['ffmpeg', '-y', '-loglevel', 'error']
    for f, h, last in zip(frames, holds, [False] * (len(frames) - 1) + [True]):
        cmd += ['-loop', '1', '-framerate', '30', '-t', f'{h + (0 if last else FADE):.3f}', '-i', f]
    cmd += ['-i', sound]
    n = len(frames)
    parts, last, start = [f'[{i}:v]scale=1920:1080,format=yuv420p,setsar=1[v{i}]' for i in range(n)], 'v0', 0.0
    for i in range(1, n):
        start += holds[i - 1]
        parts.append(f'[{last}][v{i}]xfade=transition=fade:duration={FADE}:offset={start:.3f}[x{i}]')
        last = f'x{i}'
    out = os.path.join(folder, 'video', j['id'] + '.mp4')
    cmd += ['-filter_complex', ';'.join(parts), '-map', f'[{last}]', '-map', f'{n}:a', '-t', f'{total:.3f}', '-r', '30',
            '-c:v', 'libx264', '-preset', 'medium', '-crf', '20', '-pix_fmt', 'yuv420p', '-c:a', 'copy', '-movflags', '+faststart', out]
    subprocess.run(cmd, check=True)
    print(f'  {out}  ({total:.0f} s)')


def main():
    if len(sys.argv) < 2: sys.exit(__doc__)
    folder = sys.argv[1].rstrip('/')
    flow = json.load(open(os.path.join(folder, 'flow.json')))
    wanted = sys.argv[2:]
    for j in flow['journeys']:
        if not wanted or j['id'] in wanted: video(folder, flow, j)


if __name__ == '__main__':
    main()
