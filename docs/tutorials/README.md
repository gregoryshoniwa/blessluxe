# Tutorials: step-by-step pictures for explainer videos

Each folder here is one process flow: a written guide for the people who use it, and a set of
1920×1080 pictures (one per step) with the narration for each, ready to drop onto a video timeline.

| Flow | For | Folder |
|---|---|---|
| Forward a supplier's post → a draft to publish (Telegram and WhatsApp) | Staff, affiliates | [forward-to-draft](forward-to-draft/) |

## What is in a flow folder

- `staff.md`, `affiliate.md` — the guide itself, to read or send to someone.
- `storyboard.md` — every frame in order, how long to hold it, and the line to say over it.
- `frames/` — the pictures, named `<journey>-<step>.png`. Step `00` is the title card.
- `flow.json` — what the pictures are drawn from. Change the words here, never in a picture.

## Making the video

1. Open any editor (CapCut, Canva, DaVinci Resolve, iMovie) and make a 16:9 project at 1920×1080.
2. Add one journey's frames in order and hold each for the seconds in `storyboard.md`.
3. Record or generate the narration from the same table, one line per frame.
4. A soft cross-fade between frames is enough. A journey runs a little under a minute.

For a vertical (9:16) video, put the frame in the middle of a 1080×1920 canvas on a black or
cream background, or crop to the right half — the phone or screen sits there on its own.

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
