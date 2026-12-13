# Tutorials: step-by-step pictures for explainer videos

Each folder here is one process flow: a written guide for the people who use it, and a set of
1920×1080 pictures (one per step) with the narration for each, ready to drop onto a video timeline.

| Flow | For | Folder |
|---|---|---|
| Forward a supplier's post → a draft to publish (Telegram and WhatsApp) | Staff, affiliates | [forward-to-draft](forward-to-draft/) |
| How buying works — hold a size, pay safely, if a series doesn't fill, getting your order (9:16 for TikTok, Reels, WhatsApp) | Customers | [how-to-buy](how-to-buy/) |

## What is in a flow folder

- `staff.md`, `affiliate.md` — the guide itself, to read or send to someone.
- `storyboard.md` — every frame in order, how long to hold it, and the line to say over it.
- `frames/` — the pictures, named `<journey>-<step>.png`. Step `00` is the title card.
- `flow.json` — what the pictures are drawn from. Change the words here, never in a picture.

## Making the video — on this Mac, free apart from the voice

Two commands, both with Google's key from `.env` (`GOOGLE_AI_API_KEY`):

    python3 docs/tutorials/video.py docs/tutorials/forward-to-draft admin-whatsapp
    sh docs/tutorials/animated/hyperframes/render.sh docs/tutorials/forward-to-draft admin-whatsapp portrait

1. **`video.py`** makes the voice (Google's text-to-speech, voice Kore) and the music (Lyria, an
   original instrumental), and writes into the flow's `video/` folder: `<journey>.mp4` — the
   pictures as a slideshow — and `<journey>.timeline.json`, when each step starts and its line is
   said. Each line and the music are paid calls (about 1.5 cents a minute of voice, 4 cents a
   music clip) and are kept in `video/.cache`, so they are only made again when their words change.
   Leave out the journey to do every one. **Only the line itself goes to the voice**: a direction
   in front of it ("say warmly: …") is read aloud by this model.
2. **`animated/hyperframes/render.sh`** draws the same journey ANIMATED — messages popping into
   the chat, words typing themselves, a cursor pressing the buttons — with
   [HyperFrames](https://github.com/heygen-com/hyperframes) (Apache-2.0, HTML + GSAP captured by
   headless Chrome), on the same voice and music. Free, about 30 seconds a render. Add `portrait`
   for 9:16 (TikTok, Reels, WhatsApp): words on top, the phone or screen below, and TikTok's and
   Reels' own buttons and caption kept clear of anything that matters. It writes
   `<journey>-animated.mp4` / `<journey>-animated-9x16.mp4`. The first render downloads
   HyperFrames' own browser (about 200 MB, once).

The look is `animated/hyperframes/style.css`; the choreography is `comp.js`, worked out from each
step's picture type and timed against its spoken line — a new flow needs no new animation code.
(Remotion and Motion Canvas were tried beside it, Dec 2026: all three looked good; HyperFrames won on
render time, install size, licence and reusing the HTML these pictures are drawn with.)

**Sending them on WhatsApp**: upload the MP4 (at most 16 MB — a minute is about 4 MB) to the
library at `/admin/tutorials` with the question it answers and who it is for. LUXE then sends it
when someone asks how that works. Videos are build output and are not kept in git.

## A social video (TikTok, Reels)

A flow with `"style": "social"` (like `how-to-buy`) is made to be posted: big captions of what is
said, each word lighting as it is spoken (most people watch with the sound off), a hook of at most
seven words on the title card, an `end` card with the address, a quicker pace (`lead`, `tail`,
`seconds`) and livelier music. Its steps may show the SHOP on a phone (`"type": "shop"`: a product,
the fill meter, the size board with a size being tapped, a hold form, checkout lines, payment
choices, a collection code, a toast) — drawn only by the animation, so such a flow has no still
pictures and `video.py` makes just its sound and timing:

    python3 docs/tutorials/video.py docs/tutorials/how-to-buy
    sh docs/tutorials/animated/hyperframes/render.sh docs/tutorials/how-to-buy hold-a-size portrait

**Every rule a customer video states is one the code keeps** (hold first, pay last; 48 hours to pay;
pay the shop, never a person; credit or a voucher, never "refunded to your card"; never "free
shipping"; no figure a setting can change). When a rule changes, its line in `flow.json` changes in
the same commit and the video is made again.

## Redrawing, and adding another flow

    python3 docs/tutorials/build.py docs/tutorials/forward-to-draft

It needs Google Chrome on the machine (it takes each picture with Chrome, headless). To add a
flow, copy a folder, rewrite its `flow.json`, and run the same command on it. A step's picture
is one of three kinds: `chat` (a Telegram or WhatsApp phone with messages), `screen` (a page of
the site with rows, buttons and cards) or `title`.

**The pictures are illustrations, not screenshots.** They are drawn from the words the software
really sends and the labels the pages really use, with made-up example data (a supplier, a suit,
a code). When a message or a label changes in the code, change `flow.json` and redraw — and
replace a frame with a real screenshot whenever you have one.
