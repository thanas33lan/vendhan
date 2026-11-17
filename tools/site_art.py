# Generates the built-in website artwork (assets/site/img/*.svg), transparent backgrounds so the page theme shows through.
# Usage: python3 tools/site_art.py assets/site/img
import math, sys, os
OUT = sys.argv[1]
os.makedirs(OUT, exist_ok=True)

def gear(cx, cy, ro, ri, teeth, tw=0.45):
    pts = []
    step = 2*math.pi/teeth
    for i in range(teeth):
        a = i*step
        for frac, r in ((0, ri), (0.5-tw/2-0.08, ri), (0.5-tw/2, ro), (0.5+tw/2, ro), (0.5+tw/2+0.08, ri)):
            ang = a + frac*step
            pts.append((cx + r*math.cos(ang), cy + r*math.sin(ang)))
    return 'M' + ' L'.join(f'{x:.1f},{y:.1f}' for x, y in pts) + 'Z'

def ring(cx, cy, r, n, rr, fill, start=0):
    return ''.join(f'<circle cx="{cx + r*math.cos(start+i*2*math.pi/n):.1f}" cy="{cy + r*math.sin(start+i*2*math.pi/n):.1f}" r="{rr}" fill="{fill}"/>' for i in range(n))


# ---- theme hooks: near-black colours become CSS variables with the original colour as fallback, so when the
#      SVG is drawn inline on the website, light mode can repaint them in theme blue (as an <img> nothing changes).
import re as _re
def _lum(h):
    r, g, b = (int(h[i:i+2], 16) / 255 for i in (1, 3, 5))
    return 0.2126 * r + 0.7152 * g + 0.0722 * b
def _var(h):
    h = h.lower()
    if len(h) == 4: h = '#' + ''.join(c * 2 for c in h[1:])
    if h == '#000000': return 'var(--shade,#000)'
    l = _lum(h)
    if l < 0.13: return f'var(--ink,{h})'
    if l < 0.30: return f'var(--ink2,{h})'
    return None
def themify(svg):
    def tag(m):
        t = m.group(0)
        props = []
        def attr(am):
            name, val = am.group(1), am.group(2)
            v = _var(val)
            if v: props.append(f'{name}:{v}'); return ''
            return am.group(0)
        t = _re.sub(r'\s(fill|stroke|stop-color|flood-color)="(#[0-9a-fA-F]{3,6})"', attr, t)
        if props:
            t = t[:-2] + f' style="{";".join(props)}"/>' if t.endswith('/>') else t[:-1] + f' style="{";".join(props)}">'
        return t
    return _re.sub(r'<[a-zA-Z][^<>]*>', tag, svg)

def svg(name, body, a1='#ffb347', a2='#ff6a00', glow='#ff7a1a', gx=300, gy=215):
    s = f'''<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 450" width="600" height="450">
<defs>
<radialGradient id="bg" cx="50%" cy="38%" r="75%"><stop offset="0" stop-color="#26324a"/><stop offset=".6" stop-color="#141b29"/><stop offset="1" stop-color="#0a0e16"/></radialGradient>
<radialGradient id="glow" cx="50%" cy="50%" r="50%"><stop offset="0" stop-color="{glow}" stop-opacity=".42"/><stop offset="1" stop-color="{glow}" stop-opacity="0"/></radialGradient>
<linearGradient id="m" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f5f8fc"/><stop offset=".45" stop-color="#b9c3d1"/><stop offset=".55" stop-color="#8d98aa"/><stop offset="1" stop-color="#4d576a"/></linearGradient>
<linearGradient id="mh" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#5a6477"/><stop offset=".3" stop-color="#e9eef5"/><stop offset=".55" stop-color="#a3aebf"/><stop offset="1" stop-color="#3f4859"/></linearGradient>
<linearGradient id="d" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#4b566b"/><stop offset="1" stop-color="#171c26"/></linearGradient>
<linearGradient id="a" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="{a1}"/><stop offset="1" stop-color="{a2}"/></linearGradient>
<radialGradient id="ball" cx="35%" cy="30%" r="70%"><stop offset="0" stop-color="#ffffff"/><stop offset=".4" stop-color="#c4ccd8"/><stop offset="1" stop-color="#3c4454"/></radialGradient>
<pattern id="grid" width="30" height="30" patternUnits="userSpaceOnUse"><path d="M30 0H0V30" fill="none" stroke="#fff" stroke-opacity=".05"/></pattern>
<filter id="sh" x="-20%" y="-20%" width="140%" height="140%"><feDropShadow dx="0" dy="14" stdDeviation="12" flood-color="#000" flood-opacity=".38"/></filter>
<filter id="blur"><feGaussianBlur stdDeviation="6"/></filter>
</defs>
<ellipse cx="{gx}" cy="{gy}" rx="230" ry="200" fill="url(#glow)"/>
<ellipse cx="300" cy="395" rx="190" ry="16" fill="#000" opacity=".28" filter="url(#blur)"/>
<g filter="url(#sh)">{body}</g>
</svg>'''
    open(os.path.join(OUT, name), 'w').write(themify(s))

# 1 engine: piston + rod
svg('engine.svg', f'''
<path d="M282 230 L318 230 L338 342 L262 342Z" fill="url(#mh)"/>
<circle cx="300" cy="350" r="52" fill="url(#m)"/><circle cx="300" cy="350" r="31" fill="#121722"/><circle cx="300" cy="350" r="24" fill="none" stroke="url(#a)" stroke-width="4"/>
<circle cx="258" cy="372" r="7" fill="#2a3140"/><circle cx="342" cy="372" r="7" fill="#2a3140"/>
<rect x="205" y="78" width="190" height="170" rx="18" fill="url(#mh)"/>
<rect x="205" y="78" width="190" height="26" rx="12" fill="url(#m)"/>
<rect x="205" y="112" width="190" height="6" fill="#262d3b"/><rect x="205" y="126" width="190" height="6" fill="#262d3b"/><rect x="205" y="140" width="190" height="6" fill="url(#a)"/>
<circle cx="300" cy="200" r="24" fill="#1b2130"/><circle cx="300" cy="200" r="14" fill="url(#m)"/>
<path d="M215 160 Q215 240 240 248 L360 248 Q385 240 385 160" fill="none" stroke="#fff" stroke-opacity=".25" stroke-width="2"/>
''')

# 2 brakes: drilled disc + caliper
holes = ''.join(f'<circle cx="{285+105*math.cos(i*math.pi/9):.1f}" cy="{225+105*math.sin(i*math.pi/9):.1f}" r="6" fill="#141a25"/>' for i in range(18))
holes2 = ''.join(f'<circle cx="{285+82*math.cos(i*math.pi/9+0.17):.1f}" cy="{225+82*math.sin(i*math.pi/9+0.17):.1f}" r="5" fill="#141a25"/>' for i in range(18))
svg('brakes.svg', f'''
<circle cx="285" cy="225" r="150" fill="url(#m)"/>
<circle cx="285" cy="225" r="150" fill="none" stroke="#fff" stroke-opacity=".35" stroke-width="2"/>
<circle cx="285" cy="225" r="128" fill="none" stroke="#5c6678" stroke-opacity=".5" stroke-width="1.5"/>
{holes}{holes2}
<circle cx="285" cy="225" r="62" fill="url(#d)"/><circle cx="285" cy="225" r="40" fill="url(#mh)"/><circle cx="285" cy="225" r="16" fill="#0f141d"/>
{ring(285,225,28,5,5,'#1a2030', -1.57)}
<path d="M392 92 A170 170 0 0 1 452 250 L410 250 A128 128 0 0 0 365 128Z" fill="url(#a)"/>
<path d="M398 110 A150 150 0 0 1 438 200" fill="none" stroke="#fff" stroke-opacity=".45" stroke-width="4" stroke-linecap="round"/>
<rect x="414" y="150" width="34" height="14" rx="5" fill="#fff" opacity=".85" transform="rotate(62 431 157)"/>
''', a1='#ff5f6d', a2='#c4142b', glow='#ff3b3b')

# 3 electrical: spark plug with spark
svg('electrical.svg', f'''
<g transform="rotate(-28 300 225)">
<rect x="288" y="40" width="24" height="34" rx="6" fill="url(#mh)"/>
<rect x="270" y="70" width="60" height="120" rx="20" fill="#f3f4f6"/>
<rect x="270" y="70" width="60" height="120" rx="20" fill="url(#mh)" opacity=".35"/>
<rect x="268" y="96" width="64" height="8" rx="4" fill="#d5d9e0"/><rect x="268" y="116" width="64" height="8" rx="4" fill="#d5d9e0"/><rect x="268" y="136" width="64" height="8" rx="4" fill="#d5d9e0"/>
<path d="M250 190 L350 190 L362 214 L350 238 L250 238 L238 214Z" fill="url(#mh)"/>
<path d="M250 190 L350 190 L362 214 L238 214Z" fill="#fff" opacity=".2"/>
<rect x="268" y="238" width="64" height="82" fill="url(#mh)"/>
{''.join(f'<rect x="266" y="{244+i*11}" width="68" height="4" fill="#4a5466"/>' for i in range(7))}
<rect x="296" y="320" width="8" height="22" fill="#c6ccd6"/><path d="M280 320 L280 352 L304 352" fill="none" stroke="#9aa4b4" stroke-width="7"/>
</g>
<g transform="translate(400 335)">
<path d="M0 -40 L-14 -6 L4 -8 L-10 40 L26 -14 L6 -12 L18 -40Z" fill="url(#a)"/>
<circle cx="4" cy="0" r="46" fill="url(#glow)"/>
</g>
''', a1='#7dd3fc', a2='#2563eb', glow='#38bdf8', gx=330, gy=260)

# 4 battery
svg('battery.svg', f'''
<rect x="208" y="96" width="44" height="34" rx="6" fill="url(#mh)"/><rect x="348" y="96" width="44" height="34" rx="6" fill="url(#mh)"/>
<rect x="208" y="96" width="44" height="10" rx="5" fill="#ff5a5a"/><rect x="348" y="96" width="44" height="10" rx="5" fill="#4b5563"/>
<rect x="150" y="120" width="300" height="230" rx="22" fill="url(#d)"/>
<rect x="150" y="120" width="300" height="54" rx="22" fill="url(#a)"/>
<rect x="150" y="150" width="300" height="24" fill="url(#a)"/>
<rect x="150" y="172" width="300" height="5" fill="#000" opacity=".35"/>
<text x="230" y="158" font-family="Arial,Helvetica,sans-serif" font-size="30" font-weight="700" fill="#fff">+</text>
<text x="362" y="158" font-family="Arial,Helvetica,sans-serif" font-size="34" font-weight="700" fill="#fff">−</text>
<path d="M305 196 L262 272 L296 272 L284 334 L338 246 L304 246 L322 196Z" fill="url(#a)"/>
{''.join(f'<rect x="{176+i*16}" y="318" width="10" height="16" rx="3" fill="#22c55e" opacity="{0.35+i*0.13:.2f}"/>' for i in range(5))}
<rect x="160" y="182" width="6" height="150" rx="3" fill="#fff" opacity=".18"/>
''', a1='#fde047', a2='#f59e0b', glow='#facc15')

# 5 lubricants: oil bottle + drop
svg('lubricants.svg', f'''
<path d="M210 120 L300 120 L330 150 L330 352 Q330 362 320 362 L190 362 Q180 362 180 352 L180 150Z" fill="url(#a)"/>
<path d="M248 92 L282 92 L282 122 L248 122Z" fill="url(#d)"/><rect x="242" y="80" width="46" height="18" rx="5" fill="#1f2633"/>
<path d="M300 120 Q356 120 356 176 L356 238 Q356 250 344 250 L330 250 L330 220 L340 220 L340 176 Q340 140 306 140Z" fill="url(#a)" opacity=".9"/>
<rect x="196" y="200" width="118" height="110" rx="10" fill="#fff" opacity=".92"/>
<rect x="210" y="216" width="70" height="10" rx="5" fill="#1f2937"/><rect x="210" y="234" width="90" height="6" rx="3" fill="#9ca3af"/>
<rect x="210" y="262" width="36" height="34" rx="6" fill="url(#a)"/><rect x="254" y="262" width="46" height="8" rx="4" fill="#d1d5db"/><rect x="254" y="278" width="34" height="8" rx="4" fill="#d1d5db"/>
<rect x="188" y="140" width="10" height="200" rx="5" fill="#fff" opacity=".25"/>
<path d="M430 170 Q470 240 470 280 A40 40 0 0 1 390 280 Q390 240 430 170Z" fill="url(#a)"/>
<path d="M412 272 Q414 250 428 230" fill="none" stroke="#fff" stroke-width="6" stroke-linecap="round" opacity=".6"/>
''', a1='#fcd34d', a2='#d97706', glow='#f59e0b')

# 6 filters: oil filter + panel filter
pleats = 'M380 140 ' + ' '.join(f'L{392+i*14} {150 if i%2==0 else 330}' for i in range(10))
svg('filters.svg', f'''
<rect x="370" y="140" width="150" height="190" rx="10" fill="#e5e7eb"/>
<path d="{pleats}" fill="none" stroke="#9ca3af" stroke-width="3"/>
<rect x="362" y="130" width="166" height="210" rx="12" fill="none" stroke="url(#a)" stroke-width="12"/>
<ellipse cx="245" cy="122" rx="110" ry="30" fill="url(#mh)"/>
<rect x="135" y="122" width="220" height="200" fill="url(#a)"/>
<ellipse cx="245" cy="322" rx="110" ry="30" fill="url(#a)"/>
<rect x="135" y="122" width="220" height="44" fill="url(#d)"/>
{''.join(f'<rect x="{141+i*13}" y="126" width="5" height="36" fill="#0f141d" opacity=".55"/>' for i in range(17))}
<ellipse cx="245" cy="122" rx="110" ry="30" fill="url(#mh)"/><ellipse cx="245" cy="122" rx="40" ry="11" fill="#1f2633"/>
<rect x="160" y="196" width="170" height="86" rx="10" fill="#fff" opacity=".9"/><rect x="176" y="214" width="96" height="10" rx="5" fill="#1f2937"/><rect x="176" y="234" width="130" height="6" rx="3" fill="#9ca3af"/><rect x="176" y="250" width="110" height="6" rx="3" fill="#9ca3af"/>
<rect x="146" y="170" width="10" height="150" rx="5" fill="#fff" opacity=".25"/>
''', a1='#60a5fa', a2='#1d4ed8', glow='#3b82f6')

# 7 bearings
balls = ''.join(f'<circle cx="{300+88*math.cos(i*2*math.pi/11):.1f}" cy="{225+88*math.sin(i*2*math.pi/11):.1f}" r="19" fill="url(#ball)"/>' for i in range(11))
svg('bearings.svg', f'''
<circle cx="300" cy="225" r="150" fill="url(#m)"/>
<circle cx="300" cy="225" r="150" fill="none" stroke="#fff" stroke-opacity=".4" stroke-width="2"/>
<circle cx="300" cy="225" r="114" fill="#141a25"/>
<circle cx="300" cy="225" r="108" fill="none" stroke="url(#a)" stroke-width="5"/>
{balls}
<circle cx="300" cy="225" r="66" fill="url(#m)"/>
<circle cx="300" cy="225" r="44" fill="#0e131c"/>
<circle cx="300" cy="225" r="44" fill="none" stroke="#fff" stroke-opacity=".15" stroke-width="3"/>
''', a1='#5eead4', a2='#0d9488', glow='#14b8a6')

# 8 suspension: shock absorber with coil spring
coil = ''.join(f'<path d="M232 {118+i*24} Q300 {104+i*24} 368 {118+i*24}" fill="none" stroke="url(#a)" stroke-width="13" stroke-linecap="round"/>' for i in range(9))
coilb = ''.join(f'<path d="M232 {118+i*24} Q300 {132+i*24} 368 {130+i*24}" fill="none" stroke="#7a1d0c" stroke-width="10" stroke-linecap="round" opacity=".6"/>' for i in range(9))
svg('suspension.svg', f'''
<g transform="rotate(-18 300 225)">
<circle cx="300" cy="62" r="26" fill="url(#mh)"/><circle cx="300" cy="62" r="12" fill="#0f141d"/>
<rect x="290" y="80" width="20" height="120" fill="url(#mh)"/>
<rect x="268" y="196" width="64" height="170" rx="10" fill="url(#d)"/>
<rect x="276" y="200" width="8" height="160" rx="4" fill="#fff" opacity=".18"/>
<rect x="246" y="100" width="108" height="16" rx="6" fill="url(#mh)"/><rect x="246" y="326" width="108" height="16" rx="6" fill="url(#mh)"/>
{coilb}{coil}
<circle cx="300" cy="386" r="26" fill="url(#mh)"/><circle cx="300" cy="386" r="12" fill="#0f141d"/>
</g>
''', a1='#fb923c', a2='#ea580c')

# 9 shelves (store racks)
boxes = ''
cols = ['url(#a)', '#3b82f6', '#e5e7eb', '#22c55e', '#ef4444', '#f59e0b', '#a855f7', '#64748b']
import random
random.seed(7)
for row, y in enumerate((88, 186, 284)):
    x = 92
    while x < 500:
        w = random.choice((46, 58, 70)); h = random.choice((54, 66, 76))
        if x + w > 508: break
        c = random.choice(cols)
        boxes += f'<rect x="{x}" y="{y+82-h}" width="{w}" height="{h}" rx="4" fill="{c}"/><rect x="{x+8}" y="{y+82-h+12}" width="{w-16}" height="8" rx="3" fill="#fff" opacity=".7"/><rect x="{x}" y="{y+82-h}" width="{w}" height="6" fill="#fff" opacity=".18"/>'
        x += w + 6
svg('shelves.svg', f'''
<rect x="78" y="60" width="444" height="320" rx="10" fill="#121826" stroke="#3a4558" stroke-width="4"/>
{boxes}
<rect x="80" y="170" width="440" height="10" fill="url(#mh)"/><rect x="80" y="268" width="440" height="10" fill="url(#mh)"/><rect x="80" y="366" width="440" height="12" fill="url(#mh)"/>
<rect x="72" y="56" width="14" height="330" rx="4" fill="url(#mh)"/><rect x="514" y="56" width="14" height="330" rx="4" fill="url(#mh)"/>
''', gy=200)

# 10 tools: crossed wrenches + gear
svg('tools.svg', f'''
<path d="{gear(300,225,150,128,16)}" fill="url(#d)" opacity=".85"/><circle cx="300" cy="225" r="84" fill="#121826"/>
<g transform="rotate(45 300 225)">
<rect x="284" y="70" width="32" height="250" rx="12" fill="url(#mh)"/>
<path d="M260 40 A50 50 0 1 0 340 40 L326 70 L316 52 L284 52 L274 70Z" fill="url(#mh)"/>
<circle cx="300" cy="340" r="36" fill="url(#mh)"/><circle cx="300" cy="340" r="18" fill="#121826"/>
</g>
<g transform="rotate(-45 300 225)">
<rect x="286" y="80" width="28" height="240" rx="12" fill="url(#a)"/>
<path d="M262 50 A46 46 0 1 0 338 50 L324 78 L314 60 L286 60 L276 78Z" fill="url(#a)"/>
<path d="M270 330 L330 330 L340 370 L260 370Z" fill="url(#a)"/>
<rect x="294" y="110" width="6" height="190" rx="3" fill="#fff" opacity=".3"/>
</g>
''')

# 11 wheel
spokes = ''.join(f'<path d="M300 225 L{300+92*math.cos(i*2*math.pi/5-0.2):.1f} {225+92*math.sin(i*2*math.pi/5-0.2):.1f} L{300+92*math.cos(i*2*math.pi/5+0.2):.1f} {225+92*math.sin(i*2*math.pi/5+0.2):.1f}Z" fill="url(#m)"/>' for i in range(5))
svg('wheel.svg', f'''
<circle cx="300" cy="225" r="168" fill="#14181f"/>
<circle cx="300" cy="225" r="160" fill="none" stroke="#2a313d" stroke-width="18" stroke-dasharray="14 10"/>
<circle cx="300" cy="225" r="168" fill="none" stroke="#fff" stroke-opacity=".08" stroke-width="3"/>
<circle cx="300" cy="225" r="110" fill="url(#mh)"/><circle cx="300" cy="225" r="98" fill="#0e121a"/>
<circle cx="300" cy="225" r="98" fill="none" stroke="url(#a)" stroke-width="5"/>
{spokes}
<circle cx="300" cy="225" r="34" fill="url(#m)"/>{ring(300,225,20,5,4,'#1a2030', -1.57)}<circle cx="300" cy="225" r="9" fill="url(#a)"/>
''')

# 12 headlight
svg('headlight.svg', f'''
<path d="M300 225 L600 120 L600 330Z" fill="url(#glow)" opacity=".9"/>
<path d="M330 225 L600 160 L600 290Z" fill="#fff" opacity=".08"/>
<circle cx="250" cy="225" r="140" fill="url(#d)"/>
<circle cx="250" cy="225" r="126" fill="url(#mh)"/>
<circle cx="250" cy="225" r="110" fill="#e9f3ff"/>
<circle cx="250" cy="225" r="110" fill="url(#glow)"/>
{''.join(f'<path d="M250 225 L{250+110*math.cos(i*math.pi/8):.1f} {225+110*math.sin(i*math.pi/8):.1f}" stroke="#9fb3c8" stroke-opacity=".5" stroke-width="2"/>' for i in range(16))}
<circle cx="250" cy="225" r="34" fill="#fff"/><circle cx="250" cy="225" r="20" fill="url(#a)"/>
<path d="M170 160 A100 100 0 0 1 240 128" fill="none" stroke="#fff" stroke-width="8" stroke-linecap="round" opacity=".8"/>
''', a1='#fef9c3', a2='#facc15', glow='#fde68a', gx=330)

# 13 chain sprocket
links = ''.join(f'<rect x="{80+i*30}" y="356" width="34" height="18" rx="9" fill="none" stroke="url(#mh)" stroke-width="6"/>' for i in range(15))
svg('chain.svg', f'''
<path d="{gear(300,200,140,124,36,0.5)}" fill="url(#mh)"/>
<circle cx="300" cy="200" r="104" fill="#141a25"/>
{''.join(f'<path d="M{300+58*math.cos(i*2*math.pi/5):.1f} {200+58*math.sin(i*2*math.pi/5):.1f} m-26 0 a26 26 0 1 0 52 0 a26 26 0 1 0 -52 0" fill="url(#a)" opacity=".9"/>' for i in range(5))}
<circle cx="300" cy="200" r="44" fill="url(#m)"/><circle cx="300" cy="200" r="20" fill="#0e121a"/>
{links}
''')

# 14 gears
svg('gears.svg', f'''
<path d="{gear(240,210,130,110,18)}" fill="url(#mh)"/><circle cx="240" cy="210" r="76" fill="url(#d)"/><circle cx="240" cy="210" r="30" fill="url(#m)"/><circle cx="240" cy="210" r="12" fill="#0e121a"/>
{ring(240,210,52,6,9,'#0e121a')}
<path d="{gear(410,300,84,68,12)}" fill="url(#a)"/><circle cx="410" cy="300" r="40" fill="#1a2030"/><circle cx="410" cy="300" r="16" fill="url(#m)"/>
<path d="{gear(420,120,58,46,10)}" fill="url(#m)"/><circle cx="420" cy="120" r="20" fill="#1a2030"/>
''')

# 15 about: storefront
stripes = ''.join(f'<path d="M{100+i*40} 120 L{140+i*40} 120 L{140+i*40} 160 Q{120+i*40} 176 {100+i*40} 160Z" fill="{"url(#a)" if i%2==0 else "#f8fafc"}"/>' for i in range(10))
svg('about.svg', f'''
<rect x="90" y="70" width="420" height="320" rx="8" fill="#1b2232"/>
<rect x="90" y="70" width="420" height="52" rx="8" fill="url(#d)"/>
<rect x="190" y="82" width="220" height="28" rx="6" fill="url(#a)"/>
<rect x="210" y="92" width="180" height="8" rx="4" fill="#fff" opacity=".9"/>
{stripes}
<rect x="118" y="196" width="190" height="170" rx="6" fill="#0d1320" stroke="url(#mh)" stroke-width="6"/>
<rect x="124" y="250" width="178" height="5" fill="#3a4558"/><rect x="124" y="306" width="178" height="5" fill="#3a4558"/>
{''.join(f'<rect x="{132+i*34}" y="{216 if i%2 else 222}" width="26" height="{34 if i%2 else 28}" rx="3" fill="{["url(#a)","#3b82f6","#22c55e","#e5e7eb","#ef4444"][i]}"/>' for i in range(5))}
{''.join(f'<rect x="{132+i*34}" y="{272 if i%2==0 else 276}" width="26" height="{34 if i%2==0 else 30}" rx="3" fill="{["#f59e0b","#e5e7eb","url(#a)","#a855f7","#3b82f6"][i]}"/>' for i in range(5))}
<path d="M140 210 L200 360" stroke="#fff" stroke-opacity=".08" stroke-width="22"/>
<rect x="340" y="196" width="140" height="194" rx="6" fill="url(#mh)"/><rect x="352" y="208" width="116" height="182" fill="#0d1320"/>
<circle cx="452" cy="300" r="6" fill="url(#a)"/>
<rect x="60" y="388" width="480" height="10" rx="4" fill="#3a4558"/>
''', gy=230)
print('ok')
