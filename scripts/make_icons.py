"""Draw the app icons used when the app is installed on a phone or computer.

Usage:  python scripts/make_icons.py      (needs Pillow)
Writes icons/*.png. Forest-green background, lime disc, forest "D".
"""
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont

FOREST = (31, 61, 23, 255)
LIME = (181, 236, 124, 255)
root = Path(__file__).resolve().parent.parent
out = root / "icons"
out.mkdir(exist_ok=True)
FONT = "C:/Windows/Fonts/seguibl.ttf"


def draw(size, rounded, disc=0.66):
    s = size * 4  # draw large, then shrink for smooth edges
    im = Image.new("RGBA", (s, s), (0, 0, 0, 0))
    d = ImageDraw.Draw(im)
    if rounded:
        d.rounded_rectangle([0, 0, s - 1, s - 1], radius=int(s * 0.22), fill=FOREST)
    else:
        d.rectangle([0, 0, s, s], fill=FOREST)
    r = s * disc / 2
    c = s / 2
    d.ellipse([c - r, c - r, c + r, c + r], fill=LIME)
    try:
        f = ImageFont.truetype(FONT, int(s * disc * 0.62))
    except OSError:
        f = ImageFont.load_default()
    box = d.textbbox((0, 0), "D", font=f)
    w, h = box[2] - box[0], box[3] - box[1]
    d.text((c - w / 2 - box[0] + s * 0.012, c - h / 2 - box[1]), "D", font=f, fill=FOREST)
    return im.resize((size, size), Image.LANCZOS)


draw(192, True).save(out / "icon-192.png")
draw(512, True).save(out / "icon-512.png")
draw(512, False, disc=0.56).save(out / "icon-maskable-512.png")  # content kept inside the safe zone
draw(180, False).convert("RGB").save(out / "apple-touch-icon.png")
draw(32, True).save(out / "favicon-32.png")
print("wrote", sorted(p.name for p in out.iterdir()))
