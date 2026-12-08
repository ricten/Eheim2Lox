"""Erzeugt das Logo und die LoxBerry-Plugin-Icons im Stil von Senec2Lox / Nut2Lox / Fronius2Lox.

Aufruf (aus dem Repo-Ordner):  python tools/make_logo.py
Benoetigt Pillow. Schrift: Arial Bold (Windows) bzw. DejaVu Sans Bold.

Ausgabe:
  docs/logo/eheim2lox.png                     gruener, runder LoxBerry-Stil
  eheim2lox/icons/icon_{64,128,256,512}.png    dasselbe als Plugin-Icons

Links ein Aussenfilter (eigene, schematische Darstellung), rechts der Miniserver (wie bei Senec2Lox) - Eheim2Lox: vom Filter zu Loxone,
dazwischen ein Doppelpfeil (lesen und steuern),
darunter der Name "Eheim2Lox".
"""
import math
import os
from PIL import Image, ImageDraw, ImageFont, ImageOps

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SS = 4  # Supersampling

G_LIGHT, G_DARK = (141, 198, 63), (63, 125, 16)        # Gruenverlauf
LABEL = "Eheim2Lox"
LABEL_WIDTH = 310      # Breite der Beschriftung im 512er-Raster
LABEL_BASE = 352       # Grundlinie
OX, OY = -6, 29         # Verschiebung der ganzen Gruppe (Filter, Miniserver, Name): Mittelpunkt der Gruppe (x 84..428, y 106..352) liegt etwa im Kreismittelpunkt (256, 256)

PRINTER = (110, 109, 214, 262)             # x1, y1, x2, y2 (Aussenfilter, links; Name wie in den anderen Logo-Skripten)
MINISERVER = (272, 152, 428, 240)          # x1, y1, x2, y2 (gruenes Gehaeuse, Draufsicht, rechts)
LINK_Y = 196                               # Verbindungslinie (Mitte beider Geraete)
LINK_X = (230, 256)


def miniserver_shapes():
    """Miniserver als gruenes Gehaeuse (Draufsicht), identisch zu Senec2Lox.

    Formen: ("rrect", x1, y1, x2, y2, radius, rgba) | ("circle", cx, cy, r, rgba) | ("ellipse", cx, cy, rx, ry, rgba) | ("line", x1, y1, x2, y2, breite, rgba)
    """
    x1, y1, x2, y2 = MINISERVER
    white = (255, 255, 255, 255)
    green = (104, 190, 64, 255)
    dark = (38, 48, 38, 255)
    teal, orange, blue = (38, 172, 172, 255), (242, 140, 28, 255), (40, 120, 200, 255)
    red = (226, 42, 72, 255)
    sh = []
    sh.append(("rrect", x1 + 70, y1 - 15, x1 + 98, y1 + 6, 0, white))
    sh.append(("rrect", x1 + 72, y1 - 13, x1 + 96, y1 + 6, 0, teal))
    sh.append(("rrect", x1 + 116, y1 - 15, x1 + 134, y1 + 6, 0, white))
    sh.append(("rrect", x1 + 118, y1 - 13, x1 + 132, y1 + 6, 0, orange))
    for i, c in enumerate((orange, blue, white)):
        tx = x1 + 12 + i * 15
        sh.append(("rrect", tx - 2, y2 - 4, tx + 10, y2 + 16, 0, white))
        sh.append(("rrect", tx, y2 - 4, tx + 8, y2 + 14, 0, c))
    sh.append(("rrect", x1 + 78, y2 - 6, x2 - 6, y2 + 12, 0, white))
    sh.append(("rrect", x1 + 80, y2 - 4, x2 - 8, y2 + 10, 0, red))
    for i in range(12):
        sh.append(("circle", x1 + 88 + i * 5.6, y2 + 3, 1.6, white))
    sh.append(("rrect", x1 - 3, y1 - 3, x2 + 3, y2 + 3, 2, white))
    sh.append(("rrect", x1, y1, x2, y2, 0, green))
    sh.append(("rrect", x1 + 52, y1 + 36, x2 - 14, y1 + 46, 0, dark))
    sh.append(("rrect", x1 + 60, y1 + 39, x1 + 92, y1 + 43, 0, (200, 210, 200, 255)))
    sh.append(("rrect", x2 - 50, y1 + 39, x2 - 22, y1 + 43, 0, (120, 135, 120, 255)))
    return sh


def printer_shapes():
    """Aussenfilter als flaches Icon (eigene, schematische Darstellung): dunkler Behaelter mit weissem Rand, Kopf mit zwei
    Schlauchanschluessen und rundem Bedienring, Rippen am Behaelter, Wassertropfen als Hinweis auf den Durchfluss."""
    x1, y1, x2, y2 = PRINTER
    white = (255, 255, 255, 255)
    body, body_light = (44, 50, 58, 255), (70, 78, 88, 255)
    head = (92, 100, 110, 255)
    hose = (150, 205, 235, 255)
    ring, ring_dark = (40, 170, 230, 255), (24, 120, 180, 255)
    drop = (120, 200, 245, 255)
    cx = (x1 + x2) / 2
    sh = []
    # Schlaeuche mit Anschluessen (oben)
    for hx in (x1 + 26, x2 - 26):
        sh.append(("rrect", hx - 9, y1 - 3, hx + 9, y1 + 26, 5, white))
        sh.append(("rrect", hx - 6, y1, hx + 6, y1 + 26, 3, hose))
    # Kopf (Deckel) und Behaelter mit weissem Rand
    sh.append(("rrect", x1 - 3, y1 + 19, x2 + 3, y2 + 3, 16, white))
    sh.append(("rrect", x1, y1 + 22, x2, y2, 14, body))
    sh.append(("rrect", x1, y1 + 22, x2, y1 + 46, 12, head))
    sh.append(("rrect", x1, y1 + 36, x2, y1 + 46, 0, head))
    sh.append(("rrect", x1, y1 + 46, x2, y1 + 49, 0, white))
    # Rippen am Behaelter
    for i in range(4):
        rx = x1 + 18 + i * (x2 - x1 - 36) / 3
        sh.append(("rrect", rx - 3, y1 + 104, rx + 3, y2 - 14, 3, body_light))
    # runder Bedienring mit Anzeige
    ry = y1 + 76
    sh.append(("circle", cx, ry, 24, white))
    sh.append(("circle", cx, ry, 21, ring))
    sh.append(("circle", cx, ry, 14, ring_dark))
    sh.append(("circle", cx, ry, 9, white))
    # Wassertropfen links vom Filter (Durchfluss)
    for dx, dy, rr in ((x1 - 16, y1 + 70, 5.5), (x1 - 22, y1 + 92, 4.2), (x1 - 15, y1 + 112, 3.2)):
        sh.append(("poly", [(dx, dy - rr * 2.2), (dx - rr, dy), (dx + rr, dy)], drop))
        sh.append(("circle", dx, dy, rr, drop))
    # Fuesse
    for fx in (x1 + 14, x2 - 30):
        sh.append(("rrect", fx, y2 + 2, fx + 16, y2 + 9, 3, white))
    return sh


def _font(px: int) -> ImageFont.FreeTypeFont:
    for path in (r"C:\Windows\Fonts\arialbd.ttf", "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
                 "/Library/Fonts/Arial Bold.ttf"):
        if os.path.exists(path):
            return ImageFont.truetype(path, px)
    return ImageFont.load_default()


def label_px() -> float:
    """Schriftgroesse, bei der LABEL genau LABEL_WIDTH breit ist."""
    f = _font(200)
    try:
        w = ImageDraw.Draw(Image.new("L", (10, 10))).textlength(LABEL, font=f)
    except Exception:
        return 60.0
    return 200 * LABEL_WIDTH / w if w else 60.0


def render(size: int) -> Image.Image:
    k = size * SS / 512.0
    S = size * SS
    D = int(480 * k)
    off = int(16 * k)

    # Kreis mit Radialverlauf (Lichtpunkt oben links)
    g = Image.radial_gradient("L").resize((int(1.8 * D), int(1.8 * D)), Image.BICUBIC)
    left, top = int(0.9 * D - 0.40 * D), int(0.9 * D - 0.34 * D)
    g = g.crop((left, top, left + D, top + D))
    disc = ImageOps.colorize(g, G_LIGHT, G_DARK).convert("RGBA")
    mask = Image.new("L", (D, D), 0)
    ImageDraw.Draw(mask).ellipse((0, 0, D - 1, D - 1), fill=255)
    img = Image.new("RGBA", (S, S), (0, 0, 0, 0))
    img.paste(disc, (off, off), mask)

    ov = Image.new("RGBA", (S, S), (0, 0, 0, 0))
    d = ImageDraw.Draw(ov)

    def r(x1, y1, x2, y2):
        return [x1 * k, y1 * k, x2 * k, y2 * k]

    # dezenter Glanz oben und feiner Innenring
    d.ellipse(r(60, 24, 452, 250), fill=(255, 255, 255, 34))
    d.ellipse(r(34, 34, 478, 478), outline=(255, 255, 255, 70), width=max(1, int(3 * k)))

    def draw(shapes):
        for sh in shapes:
            if sh[0] == "rrect":
                _, x1, y1, x2, y2, rad, c = sh
                d.rounded_rectangle(r(x1 + OX, y1 + OY, x2 + OX, y2 + OY), radius=rad * k, fill=c)
            elif sh[0] == "circle":
                _, cx, cy, rr, c = sh
                d.ellipse(r(cx - rr + OX, cy - rr + OY, cx + rr + OX, cy + rr + OY), fill=c)
            elif sh[0] == "poly":
                _, pts, c = sh
                d.polygon([((px + OX) * k, (py + OY) * k) for px, py in pts], fill=c)
            elif sh[0] == "ellipse":
                _, cx, cy, rx, ry, c = sh
                d.ellipse(r(cx - rx + OX, cy - ry + OY, cx + rx + OX, cy + ry + OY), fill=c)
            else:
                _, x1, y1, x2, y2, w, c = sh
                d.line([((x1 + OX) * k, (y1 + OY) * k), ((x2 + OX) * k, (y2 + OY) * k)], fill=c, width=max(1, int(w * k)))

    draw(printer_shapes())
    draw(miniserver_shapes())
    # Verbindung mit zwei Pfeilspitzen (Filter <-> Miniserver)
    ly = (LINK_Y + OY) * k
    d.line([((LINK_X[0] + 4 + OX) * k, ly), ((LINK_X[1] - 4 + OX) * k, ly)], fill="white", width=int(7 * k))
    d.polygon([((LINK_X[1] + 8 + OX) * k, ly), ((LINK_X[1] - 6 + OX) * k, ly - 11 * k),
               ((LINK_X[1] - 6 + OX) * k, ly + 11 * k)], fill="white")
    d.polygon([((LINK_X[0] - 8 + OX) * k, ly), ((LINK_X[0] + 6 + OX) * k, ly - 11 * k),
               ((LINK_X[0] + 6 + OX) * k, ly + 11 * k)], fill="white")
    # Beschriftung: Name in einer Zeile
    font = _font(int(label_px() * k))
    d.text((256 * k, (LABEL_BASE + OY) * k), LABEL, font=font, fill="white", anchor="ms")
    img = Image.alpha_composite(img, ov)
    return img.resize((size, size), Image.LANCZOS)


if __name__ == "__main__":
    logo_dir = os.path.join(ROOT, "docs", "logo")
    icon_dir = os.path.join(ROOT, "eheim2lox", "icons")
    os.makedirs(logo_dir, exist_ok=True)
    os.makedirs(icon_dir, exist_ok=True)
    render(512).save(os.path.join(logo_dir, "eheim2lox.png"))
    for s in (64, 128, 256, 512):
        render(s).save(os.path.join(icon_dir, "icon_%d.png" % s))
    print("Logo und Icons geschrieben")
