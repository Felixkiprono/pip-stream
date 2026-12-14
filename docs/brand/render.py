# Renders every PNG/ICO from the SVGs:  python3 docs/brand/render.py docs/brand public
# Needs cairosvg and Pillow. Writes docs/brand/png/*, docs/brand/favicon.ico and the live copies in public/.
import io, os, sys
import cairosvg
from PIL import Image

BRAND, PUBLIC = sys.argv[1], sys.argv[2]
SVG, PNG = os.path.join(BRAND, 'svg'), os.path.join(BRAND, 'png')
os.makedirs(PNG, exist_ok=True)

def render(name, out, w=None, h=None, bg=None, path=None):
    data = cairosvg.svg2png(url=os.path.join(SVG, name), output_width=w, output_height=h)
    im = Image.open(io.BytesIO(data)).convert('RGBA')
    if bg:
        flat = Image.new('RGBA', im.size, bg); flat.alpha_composite(im); im = flat.convert('RGB')
    im.save(path or os.path.join(PNG, out), optimize=True)
    return im

for n in (16, 32, 48, 64, 128, 256, 512, 1024):
    render('mark.svg', f'mark-{n}.png', n, n)
render('mark-light.svg', 'mark-light-512.png', 512, 512)
render('mark-blue.svg', 'mark-blue-512.png', 512, 512)
render('mark-glyph.svg', 'mark-glyph-512.png', 512)
render('mark-glyph-dark.svg', 'mark-glyph-dark-512.png', 512)
for h in (64, 128):
    render('logo.svg', f'logo-{h}.png', h=h)
    render('logo-dark.svg', f'logo-dark-{h}.png', h=h)
render('logo-stacked.svg', 'logo-stacked.png', 1000)
render('logo-stacked-dark.svg', 'logo-stacked-dark.png', 1000)
render('apple-touch.svg', 'apple-touch-icon.png', 180, 180, bg='#0b1220')
render('apple-touch.svg', 'icon-192.png', 192, 192)
render('apple-touch.svg', 'icon-512.png', 512, 512)
render('maskable.svg', 'maskable-512.png', 512, 512)
render('bot-avatar.svg', 'bot-avatar-640.png', 640, 640, bg='#0b1220', path=os.path.join(BRAND, 'bot-avatar-640.png'))
render('bot-avatar.svg', 'bot-avatar-1280.png', 1280, 1280, bg='#0b1220')
render('bot-description.svg', 'bot-description-640x360.png', 640, 360)
render('bot-description.svg', 'bot-description-1280x720.png', 1280, 720)
# Google OAuth consent screen: square PNG, 120x120, under 1 MB
render('apple-touch.svg', 'google-oauth-120.png', 120, 120, bg='#0b1220')
# Email header: the light lockup at 2x for retina, shown at 40px high
render('logo.svg', 'email-logo.png', h=80)

ico = [Image.open(os.path.join(PNG, f'mark-{n}.png')) for n in (16, 32, 48)]
ico[2].save(os.path.join(BRAND, 'favicon.ico'), sizes=[(16, 16), (32, 32), (48, 48)], append_images=ico[:2])

# live copies served by the app
icons = os.path.join(PUBLIC, 'icons'); os.makedirs(icons, exist_ok=True)
import shutil
shutil.copy(os.path.join(BRAND, 'favicon.ico'), os.path.join(PUBLIC, 'favicon.ico'))
for f in ('apple-touch-icon.png', 'icon-192.png', 'icon-512.png', 'maskable-512.png', 'email-logo.png'):
    shutil.copy(os.path.join(PNG, f), os.path.join(icons, f))
shutil.copy(os.path.join(SVG, 'favicon.svg'), os.path.join(icons, 'icon.svg'))
shutil.copy(os.path.join(SVG, 'maskable.svg'), os.path.join(icons, 'maskable.svg'))
print('done')
