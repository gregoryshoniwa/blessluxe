// Gets one journey ready to render: its timing (written by docs/tutorials/video.py) and its sound
// (taken from the slideshow video video.py made, so both versions carry the very same voice and music).
//   FLOW=../../forward-to-draft JOURNEY=admin-whatsapp FORMAT=portrait node build.mjs
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const here = fileURLToPath(new URL('.', import.meta.url));
const flow = (process.env.FLOW || here + '../../forward-to-draft').replace(/\/$/, '');
const journey = process.env.JOURNEY || 'admin-whatsapp';
const timing = `${flow}/video/${journey}.timeline.json`;
const slideshow = `${flow}/video/${journey}.mp4`;
if (!fs.existsSync(timing) || !fs.existsSync(slideshow)) {
  console.error(`Make the voice first:  python3 docs/tutorials/video.py ${flow} ${journey}`);
  process.exit(1);
}
const t = JSON.parse(fs.readFileSync(timing, 'utf8'));
fs.mkdirSync(here + 'assets', { recursive: true });
fs.mkdirSync(here + 'vendor', { recursive: true });
fs.writeFileSync(here + 'assets/timeline.js', 'window.TIMELINE = ' + JSON.stringify(t) + ';\n');
execFileSync('ffmpeg', ['-y', '-loglevel', 'error', '-i', slideshow, '-vn', '-c:a', 'copy', here + 'assets/audio.m4a']);
fs.copyFileSync(here + 'node_modules/gsap/dist/gsap.min.js', here + 'vendor/gsap.min.js');
// The root's length is the timeline's; FORMAT=portrait makes the 9:16 film (TikTok, Reels, WhatsApp held upright).
let html = fs.readFileSync(here + 'index.html', 'utf8');
const portrait = process.env.FORMAT === 'portrait';
const [W, H] = portrait ? [1080, 1920] : [1920, 1080];
html = html.replace(/data-duration="[\d.]+"/g, `data-duration="${t.total}"`)
  .replace(/data-width="\d+"/, `data-width="${W}"`).replace(/data-height="\d+"/, `data-height="${H}"`)
  .replace(/content="width=\d+, height=\d+"/, `content="width=${W}, height=${H}"`)
  .replace(/<body[^>]*>/, `<body class="${portrait ? 'portrait' : 'landscape'}">`);
fs.writeFileSync(here + 'index.html', html);
console.log('ready:', journey, portrait ? '9:16' : '16:9', t.total, 's');
