#!/usr/bin/env python3
"""Generate the modernised Harari regional emblem SVGs used by the GMS design.

The geometry is a hand-built redraw of the official emblem supplied by the client
(dove over scales, green globe with arm, rising sun, Jugol wall and gate, gear,
coffee branch, wheat, bead arc). It is a DESIGN PLACEHOLDER: the client must
supply the official vector and confirm usage rights (see docs/00-open-questions.md).

Usage: python3 tools/build_emblem.py   (writes into docs/13-ux-design/brand and the prototype)
"""
import math
import pathlib

ROOT = pathlib.Path(__file__).resolve().parent.parent
OUT_DIRS = [ROOT / "docs/13-ux-design/brand", ROOT / "design/prototype/assets/brand"]

# Palette: emblem colours, tuned (see design-tokens.json)
C = {
    "ink": "#0E3B43",      # deep teal-navy outline (replaces pure black)
    "sky": "#7CC6EE",      # emblem field
    "green": "#3E9F4A",    # coffee leaves / globe
    "gold": "#F2CF3A",     # gear, wheat, sun
    "red": "#C8202F",      # coffee berries / scale pans
    "white": "#FFFFFF",
    "sand": "#FBF4D8",     # Living-Museum sand (gate)
    "teal": "#1FA3A6",     # Living-Museum teal (gate arch accent)
    "ochre": "#F2B93B",    # Living-Museum gate bases
}

CX, CY, R = 210, 214, 146   # main disc
SW = 4.2                     # uniform stroke weight


def pt(r, deg, cx=CX, cy=CY):
    a = math.radians(deg)
    return cx + r * math.cos(a), cy + r * math.sin(a)


def f(*xs):
    return " ".join(f"{x:.1f}" for x in xs)


def gear_path():
    """Annular sector under the disc (y-down: 0..180 deg is the lower half) with teeth."""
    r_in, r_out, r_tooth = R - 6, R + 26, R + 40
    a0, a1 = 8, 172
    d = []
    x, y = pt(r_out, a0)
    d.append(f"M {f(x, y)}")
    teeth = 9
    span = (a1 - a0) / teeth
    for i in range(teeth):
        s = a0 + i * span
        t0, t1 = s + span * 0.28, s + span * 0.72
        # outer arc to tooth start
        x, y = pt(r_out, t0); d.append(f"A {f(r_out, r_out)} 0 0 1 {f(x, y)}")
        x, y = pt(r_tooth, t0 + 1.5); d.append(f"L {f(x, y)}")
        x, y = pt(r_tooth, t1 - 1.5); d.append(f"A {f(r_tooth, r_tooth)} 0 0 1 {f(x, y)}")
        x, y = pt(r_out, t1); d.append(f"L {f(x, y)}")
        x, y = pt(r_out, s + span); d.append(f"A {f(r_out, r_out)} 0 0 1 {f(x, y)}")
    x, y = pt(r_in, a1); d.append(f"L {f(x, y)}")
    x, y = pt(r_in, a0); d.append(f"A {f(r_in, r_in)} 0 0 0 {f(x, y)} Z")
    return " ".join(d)


def beads():
    out = []
    n = 11
    for i in range(n):
        deg = 216 + i * (108 / (n - 1))
        x, y = pt(R + 16, deg)
        out.append(
            f'<ellipse cx="{x:.1f}" cy="{y:.1f}" rx="13.5" ry="9" '
            f'transform="rotate({deg + 90:.1f} {x:.1f} {y:.1f})" class="w"/>'
        )
    return "\n    ".join(out)


def quad(p0, c, p1, t):
    x = (1 - t) ** 2 * p0[0] + 2 * (1 - t) * t * c[0] + t ** 2 * p1[0]
    y = (1 - t) ** 2 * p0[1] + 2 * (1 - t) * t * c[1] + t ** 2 * p1[1]
    dx = 2 * (1 - t) * (c[0] - p0[0]) + 2 * t * (p1[0] - c[0])
    dy = 2 * (1 - t) * (c[1] - p0[1]) + 2 * t * (p1[1] - c[1])
    return x, y, math.degrees(math.atan2(dy, dx))


def coffee_branch():
    p0, c, p1 = (60, 318), (6, 170), (112, 22)
    parts = [f'<path d="M {f(*p0)} Q {f(*c)} {f(*p1)}" class="stem"/>']
    leaves, berries = [], []
    for i, t in enumerate([0.16, 0.3, 0.44, 0.58, 0.72, 0.86]):
        x, y, ang = quad(p0, c, p1, t)
        for side in (-1, 1):
            la = ang + side * 48
            lx, ly = x + 18 * math.cos(math.radians(la)), y + 18 * math.sin(math.radians(la))
            leaves.append(
                f'<ellipse cx="{lx:.1f}" cy="{ly:.1f}" rx="19" ry="8" '
                f'transform="rotate({la:.1f} {lx:.1f} {ly:.1f})" class="leaf"/>'
            )
        if i % 2 == 0 or i == 5:
            ba = ang - 95
            bx, by = x + 30 * math.cos(math.radians(ba)), y + 30 * math.sin(math.radians(ba))
            berries.append(f'<line x1="{x:.1f}" y1="{y:.1f}" x2="{bx:.1f}" y2="{by:.1f}" class="twig"/>')
            berries.append(f'<circle cx="{bx:.1f}" cy="{by:.1f}" r="6.2" class="berry"/>')
    # top bud (elongated berry)
    parts.append(f'<ellipse cx="{p1[0] + 10:.1f}" cy="{p1[1] - 8:.1f}" rx="13" ry="8.5" '
                 f'transform="rotate(-38 {p1[0] + 10:.1f} {p1[1] - 8:.1f})" class="berry"/>')
    return "\n    ".join(leaves + parts + berries)


def wheat():
    p0, c, p1 = (360, 318), (414, 170), (316, 26)
    parts = [f'<path d="M {f(*p0)} Q {f(*c)} {f(*p1)}" class="stem"/>']
    grains = []
    for t in [0.36, 0.46, 0.56, 0.66, 0.76, 0.86, 0.95]:
        x, y, ang = quad(p0, c, p1, t)
        for side in (-1, 1):
            ga = ang + 180 + side * 32  # grains point down-outward like chevrons
            gx, gy = x + 13 * math.cos(math.radians(ga)), y + 13 * math.sin(math.radians(ga))
            grains.append(
                f'<ellipse cx="{gx:.1f}" cy="{gy:.1f}" rx="15" ry="6.8" '
                f'transform="rotate({ga:.1f} {gx:.1f} {gy:.1f})" class="grain"/>'
            )
    return "\n    ".join(parts + grains)


def wall_and_gate():
    """City wall with crenellations and the Jugol gate (Living-Museum styling)."""
    top = 318
    merlons = []
    x = CX - R - 4
    while x < CX + R:
        merlons.append(f"M {f(x, top)} h 14 v -12 h 10 v 12")
        x += 24
    wall = (f'<path d="M {f(CX - R - 4, CY + R + 8)} V {top} '
            + " ".join(m.replace("M", "L", 1) for m in merlons)
            + f' L {f(CX + R + 4, top)} V {f(CY + R + 8)} Z" class="wall"/>')
    # gate tower
    gx0, gx1, gt = 170, 252, 300
    tower = [f"M {f(gx0, CY + R + 8)} V {gt}"]
    x = gx0
    while x < gx1 - 1:
        tower.append(f"h 9 v -11 h 10.5 v 11")
        x += 19.5
    tower_d = " ".join(tower) + f" L {f(gx1, gt)} V {f(CY + R + 8)} Z"
    gate = [
        f'<path d="{tower_d}" class="gate"/>',
        # side shading wall (depth)
        f'<path d="M {f(gx0, gt + 2)} l -16 10 V {CY + R + 8} h 16 Z" class="gate-side"/>',
        # arch opening (sky shows through)
        f'<path d="M 194 {CY + R + 8} V 336 a 17 17 0 0 1 34 0 V {CY + R + 8} Z" class="arch"/>',
        # ochre plinths, Living-Museum accent
        f'<rect x="176" y="337" width="16" height="22" rx="2" class="plinth"/>',
        f'<rect x="230" y="337" width="16" height="22" rx="2" class="plinth"/>',
    ]
    return wall, "\n    ".join(gate)


def sun():
    cx, cy, r = 222, 289, 19
    rays = []
    for deg in range(200, 345, 22):
        x1, y1 = pt(r + 7, deg, cx, cy)
        x2, y2 = pt(r + 17, deg, cx, cy)
        rays.append(f'<line x1="{x1:.1f}" y1="{y1:.1f}" x2="{x2:.1f}" y2="{y2:.1f}" class="ray"/>')
    return (f'<path d="M {f(cx - r, cy + 4)} a {r} {r} 0 0 1 {2 * r} 0 Z" class="sun"/>\n    '
            + "\n    ".join(rays))


def dove_and_scales():
    return f"""
    <!-- scale strings -->
    <path d="M 124 132 L 92 184 M 124 132 L 160 184 M 296 132 L 260 184 M 296 132 L 328 184" class="string"/>
    <!-- pans: red/white like the original -->
    <g class="pan">
      <path d="M 84 184 H 168 a 42 26 0 0 1 -84 0 Z" class="w"/>
      <path d="M 84 184 H 118 V 209 a 42 26 0 0 1 -34 -25 Z" class="r"/>
      <path d="M 252 184 H 336 a 42 26 0 0 1 -84 0 Z" class="w"/>
      <path d="M 252 184 H 286 V 209 a 42 26 0 0 1 -34 -25 Z" class="r"/>
    </g>
    <!-- stem to globe -->
    <rect x="203" y="160" width="14" height="30" rx="3" class="w"/>
    <!-- globe with arm -->
    <circle cx="{CX}" cy="236" r="36" class="globe"/>
    <path d="M 182 224 C 194 236 208 242 224 243 L 247 230 L 240 254 L 225 255 C 205 253 189 245 178 234 Z" class="w"/>
    <circle cx="218" cy="200" r="8" class="w"/>
    <!-- dove: stepped wings form the beam -->
    <path d="M 112 128 L 124 120 L 200 118 L 220 118 L 296 120 L 308 128 L 288 134 L 284 141 L 262 143
             L 256 150 L 236 152 L 224 162 L 196 162 L 184 152 L 164 150 L 158 143 L 136 141 L 132 134 Z" class="w"/>
    <path d="M 196 118 C 192 96 198 84 210 80 C 222 78 232 86 230 98 L 242 100 L 230 106 C 228 112 224 116 224 118 Z" class="w"/>
    <circle cx="220" cy="93" r="3" class="eye"/>"""


STYLE = """
    .o, .w, .r, .globe, .leaf, .berry, .grain, .sun, .gear, .disc, .wall, .gate, .gate-side, .arch, .plinth {{ stroke: {ink}; stroke-width: {sw}; stroke-linejoin: round; }}
    .disc {{ fill: {sky}; }}
    .w {{ fill: {white}; }}
    .r {{ fill: {red}; }}
    .globe {{ fill: {green}; }}
    .leaf {{ fill: {green}; }}
    .berry {{ fill: {red}; }}
    .grain, .sun {{ fill: {gold}; }}
    .gear {{ fill: {gold}; }}
    .wall {{ fill: {white}; }}
    .gate {{ fill: {sand}; }}
    .gate-side {{ fill: #EFE4B8; }}
    .arch {{ fill: {sky}; stroke: {teal}; stroke-width: {sw2}; }}
    .plinth {{ fill: {ochre}; }}
    .eye {{ fill: {ink}; }}
    .stem, .twig, .string, .ray {{ fill: none; stroke: {ink}; stroke-width: {sw}; stroke-linecap: round; }}
    .twig {{ stroke-width: 2.6; }}
    .string {{ stroke-width: 2.8; }}
    .ray {{ stroke-width: 3.4; }}
"""


def emblem(mono=False, title="Harari Region emblem (modernised redraw, design placeholder)"):
    pal = dict(C)
    if mono:
        for k in pal:
            if k != "ink":
                pal[k] = "#FFFFFF"
        pal["ochre"] = pal["sand"] = "#FFFFFF"
    style = STYLE.format(sw=SW, sw2=SW + 0.6, **pal)
    if mono:
        style += "    .gate-side { fill: #FFFFFF; } .r, .berry, .eye { fill: %s; }\n" % pal["ink"]
    wall, gate = wall_and_gate()
    return f"""<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 420 420" role="img" aria-labelledby="t">
  <title id="t">{title}</title>
  <style>{style}  </style>
  <defs><clipPath id="disc"><circle cx="{CX}" cy="{CY}" r="{R}"/></clipPath></defs>
  <g>
    {coffee_branch()}
  </g>
  <g>
    {wheat()}
  </g>
  <path d="{gear_path()}" class="gear"/>
  <g>
    {beads()}
  </g>
  <circle cx="{CX}" cy="{CY}" r="{R}" class="disc"/>
  <g clip-path="url(#disc)">
    {sun()}
    {wall}
    {gate}
  </g>
  <g>{dove_and_scales()}
  </g>
  <circle cx="{CX}" cy="{CY}" r="{R}" fill="none" stroke="{pal['ink']}" stroke-width="{SW + 1}"/>
</svg>
"""


def compact_mark():
    """Small-size mark for favicon / app icon: Jugol gate + dove on teal tile."""
    return f"""<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128" role="img" aria-labelledby="t">
  <title id="t">Harari GMS app mark</title>
  <rect width="128" height="128" rx="28" fill="#0B5E63"/>
  <path d="M 30 112 V 50 l 6 -7 6 7 6 -7 6 7 6 -7 6 7 6 -7 6 7 6 -7 6 7 6 -7 6 7 V 112 Z" fill="{C['sand']}"/>
  <path d="M 50 112 V 82 a 14 14 0 0 1 28 0 V 112 Z" fill="#0B5E63" stroke="{C['teal']}" stroke-width="3"/>
  <rect x="38" y="90" width="10" height="22" rx="2" fill="{C['ochre']}"/>
  <rect x="80" y="90" width="10" height="22" rx="2" fill="{C['ochre']}"/>
  <path d="M 22 30 L 30 25 L 58 24 L 70 24 L 98 25 L 106 30 L 92 34 L 84 39 L 72 40 L 66 46 L 62 46 L 56 40 L 44 39 L 36 34 Z" fill="#FFFFFF"/>
  <path d="M 58 24 C 56 14 60 9 66 8 C 72 7 77 11 76 17 L 83 18 L 76 21 C 75 23 72 24 70 24 Z" fill="#FFFFFF"/>
  <circle cx="71" cy="14" r="1.8" fill="#0B5E63"/>
</svg>
"""


LOCKUP_LANGS = [
    ("har · subtitle pending translator", "ሐረሪ ክልል", "ጌይ ሲናን — · · ·", "Noto Sans Ethiopic"),
    ("om", "NAANNOO HARARII", "Sirna Bulchiinsa Komii Uummataa", "Noto Sans"),
    ("am", "ሐረሪ ክልል", "የሕዝብ ቅሬታ አስተዳደር ሥርዓት", "Noto Sans Ethiopic"),
    ("en", "HARARI REGION", "Public Grievance Management System", "Noto Sans"),
]


def lockups():
    rows = []
    for i, (code, top, sub, font) in enumerate(LOCKUP_LANGS):
        y = 30 + i * 150
        rows.append(f"""  <g transform="translate(20 {y})">
    <image href="emblem-full.svg" width="120" height="120"/>
    <text x="140" y="56" font-family="{font}, sans-serif" font-weight="700" font-size="30" letter-spacing="6" fill="#0B5E63">{top}</text>
    <rect x="140" y="68" width="56" height="4" rx="2" fill="#F2B93B"/>
    <text x="140" y="98" font-family="{font}, sans-serif" font-size="18" fill="#1E2A2E">{sub}</text>
    <text x="640" y="20" font-family="Noto Sans, sans-serif" font-size="12" fill="#5B6B70" text-anchor="end">{code}</text>
  </g>""")
    return ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 680 620" role="img" aria-label="Harari GMS lockups">\n'
            '  <rect width="680" height="620" fill="#FFFDF6"/>\n' + "\n".join(rows) + "\n</svg>\n")


if __name__ == "__main__":
    files = {
        "emblem-full.svg": emblem(),
        "emblem-mono.svg": emblem(mono=True, title="Harari Region emblem, one-colour"),
        "mark-compact.svg": compact_mark(),
        "lockups.svg": lockups(),
    }
    for d in OUT_DIRS:
        d.mkdir(parents=True, exist_ok=True)
        for name, svg in files.items():
            (d / name).write_text(svg, encoding="utf-8")
    print("wrote", ", ".join(files), "to", len(OUT_DIRS), "dirs")
