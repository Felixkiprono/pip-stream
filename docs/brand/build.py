# Rebuilds the PipStream logo SVGs from geometry:  python3 docs/brand/build.py docs/brand/svg
# Needs shapely, fonttools and Inter Display Bold (fonts-inter). Paths are plain fills, so every SVG works without masks or fonts.
import os, sys
from shapely.geometry import Polygon, LineString, Point, box
from shapely.ops import unary_union
from shapely import affinity
from fontTools.ttLib import TTFont
from fontTools.pens.svgPathPen import SVGPathPen
from fontTools.pens.transformPen import TransformPen

OUT = sys.argv[1] if len(sys.argv) > 1 else 'svg'; os.makedirs(OUT, exist_ok=True)
BLUE, INK, NAVY, WHITE = '#0b7bff', '#0b1220', '#0b1220', '#ffffff'

# ---- the mark: an italic P. Bowl in ink (white on dark), a blue "7" stem, two blue speed lines ----
K = 0.7          # slant of bars (dx per dy)
GAP = 9          # breathing room between bowl and stem
def para(x_top_l, x_top_r, y0, y1):   # slanted bar, top edge y0, bottom y1
    d = (y1 - y0) * K
    return Polygon([(x_top_l, y0), (x_top_r, y0), (x_top_r - d, y1), (x_top_l - d, y1)])

# blue stem ("7"): top bar 460-484, a 45-degree leg down to the baseline 584, round top-right corner
stem = Polygon([(314 + 24 * K, 460), (392, 460), (392, 472), (280, 584), (214, 584), (314, 484)])
stem = stem.difference(box(380, 459, 393, 472)).union(Point(380, 472).buffer(12, quad_segs=24).intersection(box(380, 459, 393, 472)))
stem = stem.buffer(-2.5, join_style=1).buffer(2.5, join_style=1)

# bowl: slanted top bar, round right side, bottom bar, open slot above the stem
R = 64
bowl = unary_union([
    Polygon([(240, 392), (381, 392), (381, 436), (240 - 44 * K, 436)]),
    Point(380, 456).buffer(R, quad_segs=48).intersection(box(380, 380, 460, 530)),
    box(330, 456, 381, 520), box(330, 436, 381, 460),
])
slot = box(150, 436, 401, 470)                                  # counter above the stem, round top-right
slot = slot.difference(box(389, 435, 402, 448)).union(Point(389, 448).buffer(12, quad_segs=24).intersection(box(389, 435, 402, 448)))
cut = unary_union([slot, stem.buffer(GAP, join_style=1, quad_segs=24)]).buffer(10, quad_segs=24).buffer(-10, quad_segs=24)
bowl = bowl.difference(cut)
bowl = max(getattr(bowl, 'geoms', [bowl]), key=lambda g: g.area).buffer(-2, join_style=1).buffer(2, join_style=1)

lines = [Polygon([(158, 460), (300, 460), (300 - 24*K, 484), (158 - 24*K, 484)]),
         Polygon([(162, 500), (264, 500), (264 - 22*K, 522), (162 - 22*K, 522)])]
lines = [l.buffer(-2, join_style=1).buffer(2, join_style=1) for l in lines]
blue = unary_union([stem] + lines)

bowl, blue = bowl.simplify(0.12), blue.simplify(0.12)   # drop near-collinear points
minx, miny, maxx, maxy = unary_union([bowl, blue]).bounds
MW, MH = maxx - minx, maxy - miny

def d(geom, s=1.0, dx=0, dy=0):
    out = []
    for g in getattr(geom, 'geoms', [geom]):
        for ring in [g.exterior, *g.interiors]:
            pts = [((x - minx) * s + dx, (y - miny) * s + dy) for x, y in ring.coords[:-1]]
            out.append('M' + 'L'.join(f'{x:.1f} {y:.1f}'.replace('.0 ', ' ').removesuffix('.0') for x, y in pts) + 'Z')
    return ''.join(out)

def glyph(ink, accent, s, dx, dy):
    return f'<path fill="{ink}" d="{d(bowl, s, dx, dy)}"/><path fill="{accent}" d="{d(blue, s, dx, dy)}"/>'

def svg(vb, body):
    return f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="{vb}">{body}</svg>\n'

def tile(bg, ink, accent, fill=0.74, rx=112, full=False):   # 512 square
    s = 512 * fill / MW
    dx, dy = (512 - MW * s) / 2, (512 - MH * s) / 2
    rect = f'<rect width="512" height="512"{"" if full else f" rx=\"{rx}\""} fill="{bg}"/>'
    return svg('0 0 512 512', rect + glyph(ink, accent, s, dx, dy))

def bare(ink, accent):
    s = 512 / MW; h = MH * s
    return svg(f'0 0 512 {h:.1f}', glyph(ink, accent, s, 0, 0))

# ---- wordmark: Inter Display Bold as outlines, "Pip" in ink and "Stream" in blue ----
f = TTFont('/usr/share/fonts/opentype/inter/InterDisplay-Bold.otf')
gs, cmap, upm = f.getGlyphSet(), f.getBestCmap(), f['head'].unitsPerEm
CAP = f['OS/2'].sCapHeight / upm
def word(text, x0, baseline, size, tracking=-0.01):
    s = size / upm; x = 0; pen = SVGPathPen(gs)
    for ch in text:
        g = cmap[ord(ch)]
        gs[g].draw(TransformPen(pen, (s, 0, 0, -s, x0 + x * s, baseline)))
        x += gs[g].width + tracking * upm
    return pen.getCommands(), (x - tracking * upm) * s

def lockup(ink, accent, bowl_ink=None, stacked=False):
    bowl_ink = bowl_ink or ink
    if not stacked:
        s = 1.0; cap_h = MH * 0.665; size = cap_h / CAP
        base = MH * 0.80
        x0 = MW + MH * 0.27
        p1, w1 = word('Pip', x0, base, size); p2, w2 = word('Stream', x0 + w1 - 0.01 * size, base, size)
        W = x0 + w1 + w2
        body = glyph(bowl_ink, accent, s, 0, 0) + f'<path fill="{ink}" d="{p1}"/><path fill="{accent}" d="{p2}"/>'
        return svg(f'0 0 {W:.1f} {MH + MH*0.04:.1f}', body)
    size = MH * 0.62 / CAP
    p1, w1 = word('Pip', 0, 0, size); p2, w2 = word('Stream', 0, 0, size)
    tw = w1 + w2 - 0.01 * size; W = max(MW, tw)
    mx = (W - MW) / 2; tx = (W - tw) / 2; base = MH * 1.28 + MH * 0.62
    p1, _ = word('Pip', tx, base, size); p2, _ = word('Stream', tx + w1 - 0.01 * size, base, size)
    body = glyph(bowl_ink, accent, 1.0, mx, 0) + f'<path fill="{ink}" d="{p1}"/><path fill="{accent}" d="{p2}"/>'
    return svg(f'0 0 {W:.1f} {base + MH*0.18:.1f}', body)

files = {
    'mark.svg': tile(NAVY, WHITE, BLUE),                 # app icon / avatar: navy tile
    'mark-light.svg': tile(WHITE, INK, BLUE),            # white tile, for dark surroundings that need a light chip
    'mark-blue.svg': tile(BLUE, WHITE, '#bfe0ff'),        # blue tile, one-hue variant
    'mark-glyph.svg': bare(INK, BLUE),                   # no tile, light backgrounds
    'mark-glyph-dark.svg': bare(WHITE, BLUE),            # no tile, dark backgrounds
    'mark-mono.svg': bare('currentColor', 'currentColor'),
    'favicon.svg': tile(NAVY, WHITE, BLUE, fill=0.80, rx=104),
    'maskable.svg': tile(NAVY, WHITE, BLUE, fill=0.62, full=True),
    'apple-touch.svg': tile(NAVY, WHITE, BLUE, fill=0.72, full=True),
    'logo.svg': lockup(INK, BLUE),
    'logo-dark.svg': lockup(WHITE, BLUE),
    'logo-mono.svg': lockup('currentColor', 'currentColor'),
    'logo-stacked.svg': lockup(INK, BLUE, stacked=True),
    'logo-stacked-dark.svg': lockup(WHITE, BLUE, stacked=True),
}
# Telegram "What can this bot do?" picture, 16:9: navy, a faint price line, the dark lockup and the tagline
def bot_description():
    W, H = 1280, 720
    lk_h = 150; sc = lk_h / MH
    size = MH * 0.665 / CAP; base = MH * 0.80; x0 = MW + MH * 0.27
    p1, w1 = word('Pip', x0, base, size); p2, w2 = word('Stream', x0 + w1 - 0.01 * size, base, size)
    lw = (x0 + w1 + w2) * sc; lx = (W - lw) / 2; ly = 220
    reg = TTFont('/usr/share/fonts/opentype/inter/Inter-Medium.otf')
    rgs, rcmap = reg.getGlyphSet(), reg.getBestCmap(); rs = 44 / reg['head'].unitsPerEm
    tag = 'Telegram signals, copied to your broker'
    tw = sum(rgs[rcmap[ord(c)]].width for c in tag) * rs
    pen = SVGPathPen(rgs); x = (W - tw) / 2
    for c in tag:
        g = rcmap[ord(c)]; rgs[g].draw(TransformPen(pen, (rs, 0, 0, -rs, x, 500))); x += rgs[g].width * rs
    candles = ''.join(f'<rect x="{120 + i*80}" y="{560 - (i*37 % 90)}" width="3" height="{60 + (i*53 % 80)}" fill="{BLUE}" opacity=".18"/>' for i in range(14))
    body = (f'<defs><radialGradient id="bd" cx=".3" cy=".1" r="1"><stop offset="0" stop-color="#13284f"/><stop offset="1" stop-color="#060b16"/></radialGradient>'
            f'<linearGradient id="bl" x1="0" x2="1"><stop offset="0" stop-color="{BLUE}" stop-opacity=".2"/><stop offset=".6" stop-color="{BLUE}"/><stop offset="1" stop-color="#5fb0ff"/></linearGradient></defs>'
            f'<rect width="{W}" height="{H}" fill="url(#bd)"/>' + candles +
            f'<path d="M0 640 C200 600 320 560 470 545 S700 590 830 520 S1080 380 1280 350" fill="none" stroke="url(#bl)" stroke-width="6" stroke-linecap="round"/>'
            f'<g transform="translate({lx:.1f} {ly}) scale({sc:.4f})">' + glyph(WHITE, BLUE, 1, 0, 0) +
            f'<path fill="{WHITE}" d="{p1}"/><path fill="{BLUE}" d="{p2}"/></g>'
            f'<path fill="#a9b3c8" d="{pen.getCommands()}"/>')
    return svg(f'0 0 {W} {H}', body)
files['bot-description.svg'] = bot_description()

# Telegram bot profile photo: Telegram crops a circle, so the mark sits well inside it on a soft blue glow
def bot_avatar():
    fill = 0.60; sc = 512 * fill / MW
    dx, dy = (512 - MW * sc) / 2 + 6, (512 - MH * sc) / 2
    bg = (f'<defs><radialGradient id="ag" cx=".5" cy=".42" r=".62"><stop offset="0" stop-color="#16346a"/>'
          f'<stop offset=".7" stop-color="#0b1a36"/><stop offset="1" stop-color="{NAVY}"/></radialGradient></defs>'
          f'<rect width="512" height="512" fill="url(#ag)"/>')
    return svg('0 0 512 512', bg + glyph(WHITE, BLUE, sc, dx, dy))
files['bot-avatar.svg'] = bot_avatar()

for name, body in files.items():
    open(os.path.join(OUT, name), 'w').write(body)

# React source: web/src/components/logoPaths.ts (bowl and "Pip" use currentColor in the app, so they follow the theme)
if len(sys.argv) > 2:
    s = 64 / MH
    size = MH * 0.665 / CAP; base = MH * 0.80; x0 = MW + MH * 0.27
    p1, w1 = word('Pip', x0, base, size); p2, w2 = word('Stream', x0 + w1 - 0.01 * size, base, size)
    W = x0 + w1 + w2
    ts = lambda v: f'{v:.2f}'
    def scale_path(p):   # fontTools commands, scaled to the 64-high box
        import re
        return re.sub(r'-?\d+(?:\.\d+)?', lambda m: f'{float(m.group()) * s:.2f}'.replace('.00', ''), p)
    tile_s = 64 * 0.74 / MW
    open(sys.argv[2], 'w').write('\n'.join([
        '// Generated by docs/brand/build.py: do not edit by hand.',
        f'export const LOGO_W = {ts(W * s)}',
        f'export const LOGO_H = {ts(MH * 1.04 * s)}',
        f'export const MARK_W = {ts(MW * s)}',
        f'export const BOWL = "{d(bowl, s)}"',
        f'export const BLUE = "{d(blue, s)}"',
        f'export const PIP = "{scale_path(p1)}"',
        f'export const STREAM = "{scale_path(p2)}"',
        f'export const TILE_BOWL = "{d(bowl, tile_s, (64 - MW * tile_s) / 2, (64 - MH * tile_s) / 2)}"',
        f'export const TILE_BLUE = "{d(blue, tile_s, (64 - MW * tile_s) / 2, (64 - MH * tile_s) / 2)}"',
        f'export const BRAND_BLUE = "{BLUE}"',
        f'export const BRAND_NAVY = "{NAVY}"',
    ]) + '\n')
