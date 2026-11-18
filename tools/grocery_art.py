#!/usr/bin/env python3
"""Built-in website artwork for grocery shops (assets/site/img/g-*.svg). 600x450, flat style.
Background uses the --ink / --ink2 hooks like the spare-parts art, so it follows light / dark mode on the website.
Run: python3 tools/grocery_art.py   (rewrites the files)"""
import math, os
OUT = os.path.join(os.path.dirname(__file__), '..', 'assets', 'site', 'img')

def bg(glow='#f59e0b'):
    return f'''<defs>
<radialGradient id="bg" cx="50%" cy="38%" r="75%"><stop offset="0" style="stop-color:var(--ink2,#2a3a2c)"/><stop offset=".6" style="stop-color:var(--ink,#16211a)"/><stop offset="1" style="stop-color:var(--ink,#0b120d)"/></radialGradient>
<radialGradient id="glow" cx="50%" cy="50%" r="50%"><stop offset="0" stop-color="{glow}" stop-opacity=".45"/><stop offset="1" stop-color="{glow}" stop-opacity="0"/></radialGradient>
<linearGradient id="sh" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#000" stop-opacity=".18"/><stop offset=".5" stop-color="#fff" stop-opacity=".12"/><stop offset="1" stop-color="#000" stop-opacity=".2"/></linearGradient>
</defs>
<rect width="600" height="450" fill="url(#bg)"/>
<circle cx="300" cy="225" r="210" fill="url(#glow)"/>
<ellipse cx="300" cy="392" rx="230" ry="20" fill="#000" opacity=".28"/>'''

def leaf(x, y, s=1, rot=0, c='#22c55e'):
    return f'<g transform="translate({x} {y}) rotate({rot}) scale({s})"><path d="M0 0c18-22 46-24 60-14-12 20-40 30-60 14z" fill="{c}"/><path d="M4 -1c18-6 34-10 52-12" stroke="#14532d" stroke-width="2" fill="none" opacity=".5"/></g>'

def sack(x, y, w, h, color, label, grain='#fde68a', text='#7c2d12'):
    # jute sack with folded top and spilling grain
    return f'''<g transform="translate({x} {y})">
<path d="M{w*.12} 0 Q{w/2} {-h*.12} {w*.88} 0 L{w*.98} {h*.82} Q{w/2} {h*1.04} {w*.02} {h*.82}Z" fill="{color}"/>
<path d="M{w*.12} 0 Q{w/2} {-h*.12} {w*.88} 0 L{w*.98} {h*.82} Q{w/2} {h*1.04} {w*.02} {h*.82}Z" fill="url(#sh)"/>
<path d="M{w*.1} 2 Q{w/2} {h*.1} {w*.9} 2 Q{w/2} {-h*.2} {w*.1} 2z" fill="{grain}"/>
<rect x="{w*.2}" y="{h*.34}" width="{w*.6}" height="{h*.26}" rx="8" fill="#fff8e7"/>
<text x="{w/2}" y="{h*.52}" font-family="Poppins,Arial" font-weight="700" font-size="{h*.12:.0f}" fill="{text}" text-anchor="middle">{label}</text>
</g>'''

def grains(cx, cy, n, color, spread=60, seed=1):
    out = []
    for i in range(n):
        a = (i * 137.5 + seed * 31) % 360
        r = (i % 7) / 7 * spread
        x = cx + math.cos(math.radians(a)) * r * 1.6
        y = cy + math.sin(math.radians(a)) * r * .35
        out.append(f'<ellipse cx="{x:.1f}" cy="{y:.1f}" rx="4" ry="2.4" fill="{color}" transform="rotate({a:.0f} {x:.1f} {y:.1f})"/>')
    return ''.join(out)

def bowl(cx, cy, r, fill, inside):
    return f'''<g><ellipse cx="{cx}" cy="{cy}" rx="{r}" ry="{r*.28}" fill="{inside}"/>
<path d="M{cx-r} {cy} Q{cx-r*.9} {cy+r*.85} {cx} {cy+r*.85} Q{cx+r*.9} {cy+r*.85} {cx+r} {cy}Z" fill="{fill}"/>
<path d="M{cx-r} {cy} Q{cx-r*.9} {cy+r*.85} {cx} {cy+r*.85} Q{cx+r*.9} {cy+r*.85} {cx+r} {cy}Z" fill="url(#sh)"/></g>'''

def bottle(x, y, w, h, liquid, cap, label, ltext='OIL'):
    return f'''<g transform="translate({x} {y})">
<rect x="{w*.36}" y="0" width="{w*.28}" height="{h*.08}" rx="4" fill="{cap}"/>
<path d="M{w*.38} {h*.08} h{w*.24} v{h*.08} q{w*.38} {h*.06} {w*.38} {h*.2} v{h*.62} q0 {h*.04} -{w*.06} {h*.04} h-{w*.88} q-{w*.06} 0 -{w*.06} -{h*.04} v-{h*.62} q0 -{h*.14} {w*.38} -{h*.2}z" fill="{liquid}" opacity=".93"/>
<path d="M{w*.38} {h*.08} h{w*.24} v{h*.08} q{w*.38} {h*.06} {w*.38} {h*.2} v{h*.62} q0 {h*.04} -{w*.06} {h*.04} h-{w*.88} q-{w*.06} 0 -{w*.06} -{h*.04} v-{h*.62} q0 -{h*.14} {w*.38} -{h*.2}z" fill="url(#sh)"/>
<rect x="{w*.08}" y="{h*.48}" width="{w*.84}" height="{h*.26}" rx="6" fill="{label}"/>
<text x="{w/2}" y="{h*.65}" font-family="Poppins,Arial" font-weight="800" font-size="{w*.2:.0f}" fill="#fff" text-anchor="middle">{ltext}</text>
<rect x="{w*.16}" y="{h*.22}" width="{w*.08}" height="{h*.5}" rx="4" fill="#fff" opacity=".35"/>
</g>'''

def packet(x, y, w, h, color, band, text, rot=0):
    return f'''<g transform="translate({x} {y}) rotate({rot} {w/2} {h/2})">
<path d="M0 {h*.06} L{w*.1} 0 L{w*.9} 0 L{w} {h*.06} L{w} {h} L0 {h}Z" fill="{color}"/>
<path d="M0 {h*.06} L{w*.1} 0 L{w*.9} 0 L{w} {h*.06} L{w} {h} L0 {h}Z" fill="url(#sh)"/>
<rect x="0" y="{h*.02}" width="{w}" height="{h*.06}" fill="#000" opacity=".15"/>
<rect x="{w*.08}" y="{h*.42}" width="{w*.84}" height="{h*.24}" rx="5" fill="{band}"/>
<text x="{w/2}" y="{h*.58}" font-family="Poppins,Arial" font-weight="800" font-size="{w*.17:.0f}" fill="#fff" text-anchor="middle">{text}</text>
<circle cx="{w/2}" cy="{h*.25}" r="{w*.13}" fill="#fff" opacity=".85"/><circle cx="{w/2}" cy="{h*.25}" r="{w*.08}" fill="{band}"/>
</g>'''

def jar(x, y, w, h, fill, lid, text):
    return f'''<g transform="translate({x} {y})">
<rect x="{w*.08}" y="0" width="{w*.84}" height="{h*.14}" rx="6" fill="{lid}"/>
<rect x="0" y="{h*.12}" width="{w}" height="{h*.88}" rx="{w*.16}" fill="#e8f3ff" opacity=".35"/>
<rect x="{w*.06}" y="{h*.3}" width="{w*.88}" height="{h*.66}" rx="{w*.13}" fill="{fill}"/>
<rect x="{w*.12}" y="{h*.5}" width="{w*.76}" height="{h*.22}" rx="5" fill="#fff8e7"/>
<text x="{w/2}" y="{h*.65}" font-family="Poppins,Arial" font-weight="700" font-size="{w*.17:.0f}" fill="#7c2d12" text-anchor="middle">{text}</text>
<rect x="{w*.12}" y="{h*.18}" width="{w*.08}" height="{h*.7}" rx="4" fill="#fff" opacity=".35"/>
</g>'''

def box(x, y, w, h, color, text, sub='#fff'):
    return f'''<g transform="translate({x} {y})"><rect width="{w}" height="{h}" rx="8" fill="{color}"/><rect width="{w}" height="{h}" rx="8" fill="url(#sh)"/>
<rect x="{w*.1}" y="{h*.36}" width="{w*.8}" height="{h*.28}" rx="5" fill="{sub}" opacity=".9"/>
<text x="{w/2}" y="{h*.56}" font-family="Poppins,Arial" font-weight="800" font-size="{min(w*.16, h*.16):.0f}" fill="{color}" text-anchor="middle">{text}</text></g>'''

def svg(body, glow='#f59e0b'):
    return f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 450" width="600" height="450">\n{bg(glow)}\n{body}\n</svg>\n'

ART = {
 'g-rice': (sack(150, 150, 170, 220, '#c8a165', 'RICE', '#fffbeb') + sack(300, 120, 190, 250, '#b98a4e', 'PONNI', '#fffbeb') + grains(300, 395, 60, '#fffbeb', 70) + leaf(110, 140, 1, -20), '#fde68a'),
 'g-dal': (bowl(190, 300, 95, '#a16207', '#facc15') + grains(190, 300, 40, '#eab308', 40, 3) + bowl(400, 300, 95, '#7c2d12', '#f97316') + grains(400, 300, 40, '#ea580c', 40, 5)
           + bowl(295, 225, 80, '#854d0e', '#65a30d') + grains(295, 225, 32, '#4d7c0f', 32, 7), '#f59e0b'),
 'g-oil': (bottle(140, 90, 110, 290, '#facc15', '#b91c1c', '#b91c1c', 'OIL') + bottle(270, 70, 130, 310, '#eab308', '#15803d', '#15803d', 'OIL')
           + bottle(420, 140, 80, 240, '#fde047', '#1d4ed8', '#1d4ed8', 'GHEE') + leaf(90, 360, 1.1, -10), '#facc15'),
 'g-masala': (packet(120, 120, 100, 160, '#dc2626', '#7f1d1d', 'CHILLI', -6) + packet(240, 100, 110, 175, '#eab308', '#92400e', 'MANJAL') + packet(370, 125, 100, 160, '#16a34a', '#14532d', 'MALLI', 6)
              + bowl(300, 340, 70, '#7c2d12', '#ef4444'), '#ef4444'),
 'g-spices': (bowl(170, 300, 80, '#78350f', '#451a03') + ''.join(f'<circle cx="{150+i*9}" cy="{298 - (i%3)*4}" r="5" fill="#1c1917"/>' for i in range(6))
              + bowl(320, 300, 80, '#78350f', '#a16207') + ''.join(f'<path d="M{290+i*12} 292 l8 -8 l8 8 l-8 8z" fill="#7c2d12"/>' for i in range(5))
              + bowl(450, 300, 70, '#78350f', '#65a30d') + ''.join(f'<ellipse cx="{430+i*10}" cy="{298-(i%2)*4}" rx="6" ry="3" fill="#4d7c0f"/>' for i in range(5))
              + '<g transform="translate(220 120)"><rect width="160" height="22" rx="11" fill="#92400e"/><rect y="30" width="140" height="22" rx="11" fill="#7c2d12"/></g>'
              + ''.join(f'<path d="M{360+i*30} {150+i*10} l10 -14 l10 14 l-10 14z" fill="#b45309"/>' for i in range(3)), '#f97316'),
 'g-tea': (box(130, 150, 140, 190, '#15803d', 'TEA') + box(300, 130, 150, 210, '#78350f', 'COFFEE')
           + '<g transform="translate(450 280)"><path d="M0 0h90l-8 70h-74z" fill="#fff"/><path d="M90 14c26 0 26 36 -4 34" stroke="#fff" stroke-width="8" fill="none"/><ellipse cx="45" cy="2" rx="45" ry="8" fill="#92400e"/>'
           + '<path d="M30 -20c-8-14 8-18 0-34M52 -20c-8-14 8-18 0-34" stroke="#fff" stroke-width="3" fill="none" opacity=".6"/></g>', '#22c55e'),
 'g-snacks': (packet(110, 150, 120, 170, '#f97316', '#9a3412', 'CHIPS', -8) + box(250, 120, 120, 220, '#2563eb', 'BISCUIT') + packet(390, 150, 110, 170, '#db2777', '#831843', 'MIX', 8)
              + ''.join(f'<circle cx="{220+i*40}" cy="380" r="16" fill="#d97706"/><circle cx="{220+i*40}" cy="380" r="16" fill="url(#sh)"/>' for i in range(5)), '#f97316'),
 'g-soap': (box(110, 230, 130, 90, '#0ea5e9', 'SOAP') + box(250, 110, 150, 230, '#7c3aed', 'WASH')
            + bottle(420, 120, 90, 230, '#22c55e', '#14532d', '#14532d', 'LIQ') + ''.join(f'<circle cx="{150+i*28}" cy="{200-(i%3)*18}" r="{8+(i%3)*4}" fill="#e0f2fe" opacity=".6"/>' for i in range(5)), '#38bdf8'),
 'g-dryfruits': (bowl(200, 290, 100, '#78350f', '#fbbf24') + ''.join(f'<path d="M{150+i*16} {282+(i%2)*6} q8 -14 16 0 q-8 8 -16 0z" fill="#d97706"/>' for i in range(7))
                 + bowl(410, 290, 100, '#78350f', '#a16207') + ''.join(f'<ellipse cx="{360+i*16}" cy="{284+(i%2)*6}" rx="9" ry="5" fill="#fde68a"/>' for i in range(7))
                 + bowl(305, 215, 80, '#78350f', '#7c2d12') + ''.join(f'<ellipse cx="{270+i*14}" cy="{212+(i%2)*5}" rx="7" ry="4" fill="#451a03"/>' for i in range(6)), '#fbbf24'),
 'g-shelves': ('<g>' + ''.join(f'<rect x="80" y="{110+r*95}" width="440" height="10" rx="4" fill="#a16207"/>' for r in range(3))
               + ''.join(box(95 + i*70, 50, 56, 60, c, t) for i, (c, t) in enumerate([('#dc2626','RED'),('#16a34a','DAL'),('#2563eb','SALT'),('#d97706','TEA'),('#7c3aed','SOAP'),('#0ea5e9','OIL')]))
               + ''.join(jar(98 + i*70, 148, 52, 57, c, '#78350f', t) for i, (c, t) in enumerate([('#facc15','MAN'),('#ef4444','MIL'),('#65a30d','DHA'),('#f97316','MAS'),('#a16207','JEE'),('#eab308','HIN')]))
               + ''.join(sack(90 + i*72, 238, 60, 70, c, t) for i, (c, t) in enumerate([('#c8a165','RICE'),('#b98a4e','ATTA'),('#d6b47a','RAVA'),('#c8a165','SUGAR'),('#b98a4e','DAL'),('#d6b47a','MAIDA')])) + '</g>', '#f59e0b'),
 'g-about': (sack(70, 200, 150, 180, '#c8a165', 'RICE', '#fffbeb') + bottle(240, 150, 90, 230, '#facc15', '#b91c1c', '#b91c1c', 'OIL')
             + packet(350, 190, 90, 150, '#eab308', '#92400e', 'MASALA') + jar(460, 210, 80, 150, '#ef4444', '#78350f', 'PICKLE') + leaf(60, 180, 1.2, -25) + leaf(480, 190, 1, 200), '#fde68a'),
 'g-counter': ('<rect x="70" y="250" width="460" height="130" rx="12" fill="#92400e"/><rect x="70" y="250" width="460" height="18" rx="8" fill="#b45309"/>'
               + '<g transform="translate(110 170)"><rect width="120" height="80" rx="8" fill="#334155"/><rect x="10" y="10" width="100" height="40" rx="4" fill="#22c55e" opacity=".85"/><text x="60" y="38" font-family="Poppins,Arial" font-weight="800" font-size="20" fill="#052e16" text-anchor="middle">1.250 KG</text></g>'
               + '<g transform="translate(280 140)"><rect width="200" height="110" rx="10" fill="#f8fafc"/><rect x="12" y="12" width="176" height="14" rx="4" fill="#16a34a"/>'
               + ''.join(f'<rect x="12" y="{36+i*14}" width="{150-i*18}" height="7" rx="3" fill="#94a3b8"/>' for i in range(4)) + '<text x="186" y="100" font-family="Poppins,Arial" font-weight="800" font-size="16" fill="#0f172a" text-anchor="end">₹ 18,620</text></g>', '#22c55e'),
}

for name, (body, glow) in ART.items():
    with open(os.path.join(OUT, name + '.svg'), 'w') as f:
        f.write(svg(body, glow))
print('wrote', len(ART), 'files')
