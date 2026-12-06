"""Render a QR code (SVG) for a public feedback link (CLAUDE.md §23 A4). Pure Python (segno), no network.

    python qr.py --data https://example.org/f/<token> --out storage/app/ml/qr/<sha>.svg
"""
import argparse
import sys

import segno


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("--data", required=True)
    ap.add_argument("--out", required=True)
    args = ap.parse_args(argv)
    if not args.data.startswith(("http://", "https://")) or len(args.data) > 500:
        print("qr.py: --data must be an http(s) URL of at most 500 characters", file=sys.stderr)
        return 2
    qr = segno.make(args.data, error="m", micro=False)
    qr.save(args.out, kind="svg", scale=10, border=4, xmldecl=False, title="Feedback QR code")
    return 0


if __name__ == "__main__":
    sys.exit(main())
