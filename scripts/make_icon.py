#!/usr/bin/env python3
"""Renders the plugin icon as a PNG, no dependencies. Usage: make_icon.py <out.png> [size]. Supersampled 4x.
Dark Unraid-UI tile; two arrows chasing each other (the rolling update), one in Unraid orange, one in Traefik teal;
in the middle the update itself: one container, two while the new one is checked, one again."""
import math, struct, sys, zlib

out, size = sys.argv[1], int(sys.argv[2]) if len(sys.argv) > 2 else 256
SS = 4
W = size * SS
BG      = (31, 34, 41)        # Unraid dark UI
ORANGE  = (255, 140, 47)      # Unraid orange #ff8c2f (webgui palette --orange-500, the logo orange)
TEAL    = (36, 161, 193)      # Traefik #24A1C1 (traefikproxy-vertical-logo-color.svg)
WHITE   = (245, 245, 245)
cx = cy = W / 2
radius_bg = W * 0.22
ring_r, ring_w = W * 0.335, W * 0.075
gap  = 0.55                    # radians left free at each end of the two arcs
head = W * 0.15
dot_r    = W * 0.04            # one container before / after the update
box      = W * 0.085           # two containers during the update
link_w   = W * 0.02
dots     = [(cx - W * 0.17, cy), (cx + W * 0.17, cy)]
boxes    = [(cx, cy - W * 0.085), (cx, cy + W * 0.085)]


def in_tile(x, y):
    dx, dy = abs(x - cx) - (W / 2 - radius_bg), abs(y - cy) - (W / 2 - radius_bg)
    return max(dx, 0) ** 2 + max(dy, 0) ** 2 <= radius_bg ** 2


def in_arc(x, y, a0, a1):
    d = math.hypot(x - cx, y - cy)
    if abs(d - ring_r) > ring_w / 2: return False
    return a0 <= math.atan2(y - cy, x - cx) % (2 * math.pi) <= a1


def in_head(x, y, ang):
    tx, ty = cx + ring_r * math.cos(ang), cy + ring_r * math.sin(ang)
    dirx, diry = -math.sin(ang), math.cos(ang)
    nx, ny = math.cos(ang), math.sin(ang)
    px, py = x - tx, y - ty
    along, across = px * dirx + py * diry, px * nx + py * ny
    return 0 <= along <= head and abs(across) <= (head - along) * 0.8


def in_segment(x, y, a, b, w):
    (ax, ay), (bx, by) = a, b
    vx, vy = bx - ax, by - ay
    t = max(0, min(1, ((x - ax) * vx + (y - ay) * vy) / (vx * vx + vy * vy)))
    return math.hypot(x - (ax + t * vx), y - (ay + t * vy)) <= w / 2


def in_box(x, y, c):
    r = box * 0.22
    dx, dy = abs(x - c[0]) - (box / 2 - r), abs(y - c[1]) - (box / 2 - r)
    return max(dx, 0) ** 2 + max(dy, 0) ** 2 <= r * r


# arrow 1 (orange, Unraid): right half, running downwards; arrow 2 (teal, Traefik): left half, running upwards
arrows = [((gap, math.pi - gap), math.pi - gap, ORANGE), ((math.pi + gap, 2 * math.pi - gap), 2 * math.pi - gap, TEAL)]


def color_at(x, y):
    if not in_tile(x, y): return None
    for (a0, a1), h, col in arrows:
        if in_arc(x, y, a0, a1) or in_head(x, y, h): return col
    if any(in_box(x, y, b) for b in boxes): return WHITE
    if any(math.hypot(x - d[0], y - d[1]) <= dot_r for d in dots): return WHITE
    if any(in_segment(x, y, d, b, link_w) for d in dots for b in boxes): return WHITE
    return BG


rows = []
for py in range(size):
    row = bytearray([0])
    for px in range(size):
        r = g = b = a = 0
        for sy in range(SS):
            for sx in range(SS):
                c = color_at(px * SS + sx + 0.5, py * SS + sy + 0.5)
                if c is None: continue
                r += c[0]; g += c[1]; b += c[2]; a += 255
        row += bytes((r * 255 // a, g * 255 // a, b * 255 // a, a // (SS * SS))) if a else bytes((0, 0, 0, 0))
    rows.append(bytes(row))


def chunk(tag, data):
    return struct.pack('>I', len(data)) + tag + data + struct.pack('>I', zlib.crc32(tag + data) & 0xffffffff)


png = b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', size, size, 8, 6, 0, 0, 0)) \
    + chunk(b'IDAT', zlib.compress(b''.join(rows), 9)) + chunk(b'IEND', b'')
open(out, 'wb').write(png)
print(f'wrote {out} ({size}x{size}, {len(png)} bytes)')
