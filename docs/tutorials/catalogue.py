"""The tutorial library's catalogue: every finished video, under ONE file name, with what it answers.

    python3 docs/tutorials/catalogue.py

Reads each flow's journeys that have a "library" block (title, the question it answers, audience),
copies the best finished render of each into docs/tutorials/library/<journey>.mp4 (out of git — that
folder is what staff upload, all at once, at /admin/tutorials → Library), and writes
resources/tutorials/catalogue.json, which the admin reads to fill each upload in by its file name.
Run it after rendering; re-run it when a library block changes (the catalogue is committed).
"""
import json, os, shutil, subprocess, sys

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..'))
OUT = os.path.join(HERE, 'library')
CAT = os.path.join(ROOT, 'resources', 'tutorials', 'catalogue.json')
MAX = 16 * 1048576   # WhatsApp's limit — the library refuses anything bigger


def seconds(path):
    try:
        out = subprocess.run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', path], capture_output=True, text=True).stdout
        return round(float(out.strip()))
    except Exception:
        return 0


def main():
    os.makedirs(OUT, exist_ok=True)
    videos, missing = {}, []
    for flow in sorted(os.listdir(HERE)):
        fj = os.path.join(HERE, flow, 'flow.json')
        if not os.path.isfile(fj):
            continue
        f = json.load(open(fj))
        for j in f.get('journeys', []):
            lib = j.get('library')
            if not lib:
                continue
            name = j['id'] + '.mp4'
            if name in videos:
                sys.exit(f'Two journeys are both called {j["id"]} — the library needs one name each.')
            vid = os.path.join(HERE, flow, 'video')
            # portrait first: it plays best on a phone and is a Short / a Reel
            src = next((os.path.join(vid, n) for n in (j['id'] + '-animated-9x16.mp4', j['id'] + '-animated.mp4', j['id'] + '.mp4') if os.path.isfile(os.path.join(vid, n))), None)
            entry = {'title': lib['title'], 'about': lib['about'], 'audience': lib.get('audience', 'customers'), 'flow': flow, 'seconds': 0}
            if src:
                if os.path.getsize(src) > MAX:
                    print(f'  TOO BIG for WhatsApp: {src}')
                dst = os.path.join(OUT, name)
                shutil.copyfile(src, dst)
                entry['seconds'] = seconds(dst)
            else:
                missing.append(f'{flow}/{j["id"]}')
            videos[name] = entry
    os.makedirs(os.path.dirname(CAT), exist_ok=True)
    with open(CAT, 'w') as fh:
        json.dump({'about': 'Written by docs/tutorials/catalogue.py — do not edit by hand.', 'videos': videos}, fh, indent=1, ensure_ascii=False)
        fh.write('\n')
    print(f'{len(videos)} videos in the catalogue, {len(videos) - len(missing)} ready in {os.path.relpath(OUT, ROOT)}/')
    for m in missing:
        print(f'  not rendered yet: {m}')


if __name__ == '__main__':
    main()
