#!/usr/bin/env python3
"""
Draws a process flow as step-by-step pictures (1920x1080 PNG) for an explainer video.

    python3 docs/tutorials/build.py docs/tutorials/forward-to-draft

A flow is a folder with a flow.json: journeys, each a list of steps. A step has a title, what to
do, the line a narrator says, and ONE picture: a chat (Telegram or WhatsApp), a screen of the
site, or a title card. This script writes frames/<journey>-<nn>.png and a storyboard.md that
lists every frame with its narration, in order.

The pictures are ILLUSTRATIONS drawn from the words the software really sends — they are not
screenshots. Needs Google Chrome (it is run headless to take each picture).
"""
import html, json, os, subprocess, sys, tempfile

CHROME = os.environ.get('CHROME', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome')
W, H = 1920, 1080

CSS = """
*{box-sizing:border-box;margin:0;padding:0}
html,body{width:1920px;height:1080px;overflow:hidden}
body{font-family:-apple-system,'Helvetica Neue',Arial,sans-serif;background:#FAF6EE;color:#141414;display:flex}
.left{width:820px;padding:90px 70px 70px 110px;display:flex;flex-direction:column}
.brand{font-family:Georgia,'Times New Roman',serif;letter-spacing:.34em;font-size:26px;color:#B8963E}
.who{margin-top:14px;font-size:22px;letter-spacing:.16em;text-transform:uppercase;color:#6b6b6b}
.step{margin-top:auto;font-family:Georgia,serif;font-size:150px;line-height:1;color:#B8963E}
.step small{font-size:40px;color:#b9b2a2;margin-left:10px}
h1{font-family:Georgia,serif;font-weight:400;font-size:64px;line-height:1.12;margin-top:26px}
.do{font-size:31px;line-height:1.45;color:#3a3a3a;margin-top:28px}
.tip{margin-top:26px;border-left:6px solid #B8963E;background:#fff;padding:18px 22px;font-size:25px;line-height:1.4;color:#3a3a3a}
.foot{margin-top:auto;padding-top:40px;font-size:19px;color:#9a9484;letter-spacing:.04em}
.right{flex:1;background:#141414;display:flex;align-items:center;justify-content:center;position:relative}
.note{position:absolute;bottom:26px;right:34px;color:#77705f;font-size:17px;letter-spacing:.06em}

/* a phone with a chat */
.phone{width:560px;height:920px;background:#fff;border:10px solid #2b2b2b;border-radius:54px;overflow:hidden;display:flex;flex-direction:column;box-shadow:0 30px 90px rgba(0,0,0,.6)}
.bar{padding:34px 28px 20px;color:#fff;display:flex;align-items:center;gap:16px}
.bar .av{width:56px;height:56px;border-radius:50%;background:rgba(255,255,255,.25);display:flex;align-items:center;justify-content:center;font-family:Georgia,serif;font-size:26px}
.bar b{display:block;font-size:25px;font-weight:600}.bar i{font-style:normal;font-size:17px;opacity:.85}
.telegram .bar{background:#2AABEE}.whatsapp .bar{background:#075E54}
.msgs{flex:1;padding:22px 18px;display:flex;flex-direction:column;gap:14px;justify-content:flex-end}
.telegram .msgs{background:#dfe9f1}.whatsapp .msgs{background:#ece5dd}
.m{max-width:84%;padding:14px 16px;font-size:21px;line-height:1.38;border-radius:16px;white-space:pre-line;box-shadow:0 1px 1px rgba(0,0,0,.12)}
.them{align-self:flex-start;background:#fff;border-top-left-radius:4px}
.me{align-self:flex-end;border-top-right-radius:4px}
.telegram .me{background:#effdde}.whatsapp .me{background:#dcf8c6}
.fw{display:block;font-size:16px;color:#2a8bd0;margin-bottom:6px;font-style:italic}
.whatsapp .fw{color:#7a8a80}
.ph{display:grid;grid-template-columns:repeat(3,1fr);gap:5px;margin-bottom:6px}
.ph span{height:104px;background:linear-gradient(135deg,#c9b48a,#8a6f3c);display:block}
.ph span:nth-child(2){background:linear-gradient(135deg,#9aa7b8,#4c5a70)}.ph span:nth-child(3){background:linear-gradient(135deg,#d9c7c0,#9a6f66)}
.btn{display:block;margin-top:10px;text-align:center;border:1.5px solid #2AABEE;color:#1b8fd0;padding:10px;font-size:19px;border-radius:10px}
.whatsapp .btn{border-color:#128C7E;color:#128C7E}
.hl{outline:5px solid #B8963E;outline-offset:5px}
.type{margin:0 18px 20px;border-radius:26px;background:#fff;padding:15px 22px;font-size:20px;color:#9a9a9a;border:1px solid #ddd}

/* a screen of the site */
.screen{width:940px;background:#fff;box-shadow:0 30px 90px rgba(0,0,0,.6)}
.chrome{background:#ece9e2;padding:14px 20px;font-size:18px;color:#6b6b6b;display:flex;gap:14px;align-items:center}
.chrome u{width:13px;height:13px;border-radius:50%;background:#c9c4b8;display:inline-block;text-decoration:none}
.chrome span{background:#fff;padding:7px 16px;flex:1;margin-left:8px}
.page{padding:36px 40px 44px}
.crumb{font-size:18px;letter-spacing:.12em;text-transform:uppercase;color:#9a9484}
.page h2{font-family:Georgia,serif;font-weight:400;font-size:38px;margin:10px 0 22px}
.tabs{display:flex;gap:6px;margin-bottom:22px}.tabs span{padding:10px 20px;font-size:19px;border:1px solid #ddd}.tabs .on{background:#141414;color:#fff;border-color:#141414}
.row{border:1px solid #e3ddcf;padding:20px 22px;display:flex;gap:20px;align-items:center;margin-bottom:16px}
.row p{flex:1;font-size:21px;line-height:1.42;color:#444}.row p b{color:#141414}
.b{padding:14px 24px;font-size:18px;letter-spacing:.1em;text-transform:uppercase;border:1.5px solid #B8963E;color:#8a6d22;white-space:nowrap}
.b.gold{background:#B8963E;color:#fff}
.code{display:block;margin-top:12px;background:#eef8f0;border:1px solid #bfe3c8;padding:12px 14px;font-family:Menlo,monospace;font-size:19px;color:#141414}
.card{border:1px solid #e3ddcf;display:flex;gap:22px;padding:18px;margin-bottom:16px;align-items:center}
.card .pic{width:128px;height:168px;background:linear-gradient(135deg,#c9b48a,#8a6f3c);flex:none}
.card h3{font-size:25px;font-weight:600}.card p{font-size:20px;color:#555;margin-top:6px;line-height:1.4}
.pill{display:inline-block;background:#fdf3d7;color:#8a6d22;font-size:16px;padding:4px 10px;margin-top:8px;letter-spacing:.06em;text-transform:uppercase}

/* a title card */
.title{flex-direction:column;align-items:center;justify-content:center;text-align:center;background:#141414;color:#fff}
.title .brand{font-size:34px}.title h1{font-size:92px;max-width:1500px;margin-top:40px}
.title p{font-size:36px;color:#cfc8b6;margin-top:34px;max-width:1300px;line-height:1.4}
.title .chips{margin-top:54px;display:flex;gap:18px}.title .chips span{border:1.5px solid #B8963E;color:#e7cf8f;padding:14px 28px;font-size:24px;letter-spacing:.14em;text-transform:uppercase}
"""

e = html.escape


def chat(p):
    app = p['app']
    out = [f'<div class="phone {app}"><div class="bar"><div class="av">B</div><div><b>{e(p.get("name", "BLESSLUXE"))}</b><i>{e(p.get("sub", "online"))}</i></div></div><div class="msgs">']
    for m in p['messages']:
        cls = ('me' if m.get('from') == 'me' else 'them') + (' hl' if m.get('highlight') else '')
        inner = ''
        if m.get('forwarded'): inner += f'<span class="fw">Forwarded{" from " + e(m["forwarded"]) if isinstance(m["forwarded"], str) else ""}</span>'
        if m.get('photos'): inner += '<div class="ph">' + '<span></span>' * int(m['photos']) + '</div>'
        inner += e(m.get('text', ''))
        if m.get('button'): inner += f'<span class="btn">{e(m["button"])}</span>'
        out.append(f'<div class="m {cls}">{inner}</div>')
    out.append(f'</div><div class="type">{e(p.get("typing", "Message"))}</div></div>')
    return ''.join(out)


def screen(p):
    out = [f'<div class="screen"><div class="chrome"><u></u><u></u><u></u><span>{e(p.get("address", "blessluxe.com"))}</span></div><div class="page">']
    if p.get('crumb'): out.append(f'<div class="crumb">{e(p["crumb"])}</div>')
    if p.get('heading'): out.append(f'<h2>{e(p["heading"])}</h2>')
    if p.get('tabs'): out.append('<div class="tabs">' + ''.join(f'<span class="{"on" if t.startswith("*") else ""}">{e(t.lstrip("*"))}</span>' for t in p['tabs']) + '</div>')
    for r in p.get('rows', []):
        if r.get('card'):
            out.append(f'<div class="card{" hl" if r.get("highlight") else ""}"><div class="pic"></div><div style="flex:1"><h3>{e(r["card"])}</h3><p>{e(r.get("text", ""))}</p>'
                       + (f'<span class="pill">{e(r["pill"])}</span>' if r.get('pill') else '') + '</div>'
                       + (f'<span class="b gold{" hl" if r.get("press") else ""}">{e(r["button"])}</span>' if r.get('button') else '') + '</div>')
        else:
            out.append(f'<div class="row"><p><b>{e(r.get("bold", ""))}</b> {e(r.get("text", ""))}'
                       + (f'<span class="code">{e(r["code"])}</span>' if r.get('code') else '') + '</p>'
                       + (f'<span class="b{" hl" if r.get("press") else ""}">{e(r["button"])}</span>' if r.get('button') else '') + '</div>')
    out.append('</div></div>')
    return ''.join(out)


def page(flow, journey, step, n, total):
    pic = step['picture']
    if pic['type'] == 'title':
        body = (f'<body class="title"><div class="brand">BLESSLUXE</div><h1>{e(step["title"])}</h1><p>{e(step.get("do", ""))}</p>'
                + '<div class="chips">' + ''.join(f'<span>{e(c)}</span>' for c in pic.get('chips', [])) + '</div></body>')
    else:
        right = chat(pic) if pic['type'] == 'chat' else screen(pic)
        body = (f'<body><div class="left"><div class="brand">BLESSLUXE</div><div class="who">{e(journey["who"])} · {e(journey["channel"])}</div>'
                f'<div class="step">{n}<small>of {total}</small></div><h1>{e(step["title"])}</h1><p class="do">{e(step.get("do", ""))}</p>'
                + (f'<div class="tip">{e(step["tip"])}</div>' if step.get('tip') else '')
                + f'<div class="foot">{e(flow["title"])}</div></div><div class="right">{right}<div class="note">Illustration · the words are the ones the shop sends</div></div></body>')
    return f'<!doctype html><html><head><meta charset="utf-8"><style>{CSS}</style></head>{body}</html>'


def main(folder):
    flow = json.load(open(os.path.join(folder, 'flow.json')))
    frames = os.path.join(folder, 'frames')
    os.makedirs(frames, exist_ok=True)
    for old in os.listdir(frames):
        if old.endswith('.png'): os.remove(os.path.join(frames, old))
    board = [f'# {flow["title"]} — storyboard', '', flow.get('about', ''), '',
             'Each frame is 1920×1080. Put them on a timeline in this order, hold each for the seconds given, and record the narration over it.', '']
    with tempfile.TemporaryDirectory() as tmp:
        for j in flow['journeys']:
            steps = [s for s in j['steps'] if s['picture']['type'] != 'title']
            board += [f'## {j["who"]} · {j["channel"]}', '', '| Frame | Hold | On screen | Narration |', '|---|---|---|---|']
            n = 0
            for i, s in enumerate(j['steps']):
                is_title = s['picture']['type'] == 'title'
                if not is_title: n += 1
                name = f'{j["id"]}-{i:02d}.png'
                src = os.path.join(tmp, name + '.html')
                open(src, 'w').write(page(flow, j, s, n, len(steps)))
                out = os.path.abspath(os.path.join(frames, name))
                subprocess.run([CHROME, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-device-scale-factor=1',
                                f'--window-size={W},{H}', f'--screenshot={out}', 'file://' + src], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
                board.append(f'| `frames/{name}` | {s.get("seconds", 6)} s | {s["title"]} | {s.get("say", "")} |')
                print('drew', name)
            board.append('')
    open(os.path.join(folder, 'storyboard.md'), 'w').write('\n'.join(board))


if __name__ == '__main__':
    main(sys.argv[1] if len(sys.argv) > 1 else os.path.dirname(os.path.abspath(__file__)))
