#!/usr/bin/env python3
"""WCAG 2.2 contrast check for the 'Jugol' palette text/background pairs used in the prototype."""
def lum(h):
    h = h.lstrip('#'); c = [int(h[i:i+2], 16) / 255 for i in (0, 2, 4)]
    c = [x / 12.92 if x <= 0.03928 else ((x + 0.055) / 1.055) ** 2.4 for x in c]
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]
def ratio(a, b):
    la, lb = sorted([lum(a), lum(b)], reverse=True); return (la + 0.05) / (lb + 0.05)
PAIRS = [  # (use, fg, bg, min)
  ("Body text on page bg", "#1B2629", "#F6F3EA", 4.5), ("Secondary text on white", "#4D5E63", "#FFFFFF", 4.5),
  ("Secondary text on page bg", "#4D5E63", "#F6F3EA", 4.5), ("Primary button text", "#FFFFFF", "#0B5E63", 4.5),
  ("Link / primary on white", "#0B5E63", "#FFFFFF", 4.5), ("Nav text on teal-900", "#D5E9E6", "#073F43", 4.5),
  ("Gold CTA text", "#2B1D00", "#F2B93B", 4.5), ("Badge gold", "#7A4E00", "#FDF1D2", 4.5), ("Badge red", "#A61B28", "#FBE6E7", 4.5),
  ("Badge green", "#246B30", "#E3F3E5", 4.5), ("Badge sky", "#155E8A", "#E1F1FB", 4.5), ("Badge violet", "#5B3D8F", "#EEE7F8", 4.5),
  ("Badge teal", "#073F43", "#DCF1EF", 4.5), ("Danger button", "#FFFFFF", "#A61B28", 4.5), ("Hero text", "#FFFFFF", "#0B5E63", 4.5),
  ("Hotline strip", "#A61B28", "#FBE6E7", 4.5), ("Receipt code", "#073F43", "#FBF4D8", 4.5),
  ("Dark: body", "#EAF1EF", "#0C1719", 4.5), ("Dark: secondary", "#A9BBB9", "#132225", 4.5), ("Dark: primary btn", "#052B2E", "#5CC9C9", 4.5),
  ("Focus ring on light (non-text)", "#8A5A00", "#FFFFFF", 3.0), ("Focus ring on page bg (non-text)", "#8A5A00", "#F6F3EA", 3.0),
  ("Focus ring on dark teal (non-text)", "#F2B93B", "#073F43", 3.0), ("Input border (non-text)", "#87847A", "#FFFFFF", 3.0),
  ("Input border on page bg (non-text)", "#87847A", "#F6F3EA", 3.0),
]
if __name__ == "__main__":
    print("| Use | FG | BG | Ratio | Needs | Result |\n|---|---|---|---|---|---|")
    failed = 0
    for use, fg, bg, need in PAIRS:
        r = ratio(fg, bg); print(f"| {use} | `{fg}` | `{bg}` | {r:.2f}:1 | {need}:1 | {'✅' if r >= need else '❌'} |")
        failed += r < need
    raise SystemExit(1 if failed else 0)
