"""Check local Welcart sample PDFs using only Python's standard library."""

import re
import sys
import zlib
from pathlib import Path


def decode_literal(value: bytes) -> bytes:
    controls = {b"n": b"\n", b"r": b"\r", b"t": b"\t", b"b": b"\b", b"f": b"\f"}

    def unescape(match: re.Match[bytes]) -> bytes:
        token = match.group(1)
        if token[:1] in b"01234567":
            return bytes((int(token, 8) & 0xFF,))
        if token in (b"\n", b"\r", b"\r\n"):
            return b""
        return controls.get(token, token)

    return re.sub(rb"\\([0-7]{1,3}|\r\n|[\s\S])", unescape, value)


def extract(path: Path) -> str:
    pdf = path.read_bytes()
    fragments = []
    for stream in re.finditer(rb"stream\r?\n", pdf):
        end = pdf.find(b"endstream", stream.end())
        if end < 0:
            continue
        try:
            data = zlib.decompress(pdf[stream.end() : end].rstrip(b"\r\n"))
        except zlib.error:
            continue
        if b" TJ" not in data:
            continue
        for match in re.finditer(rb"\[((?:\\.|[^]])*)\]\s*TJ", data, re.DOTALL):
            for value in re.finditer(rb"\(((?:\\.|[^)])*)\)", match.group(1), re.DOTALL):
                encoded = decode_literal(value.group(1))
                if len(encoded) % 2:
                    continue
                try:
                    fragments.append(encoded.decode("utf-16-be"))
                except UnicodeDecodeError:
                    continue
    return "\n".join(fragments)


def decoded_streams(path: Path):
    pdf = path.read_bytes()
    for stream in re.finditer(rb"(?<!end)stream\r?\n", pdf):
        end = pdf.find(b"endstream", stream.end())
        if end < 0:
            continue
        try:
            yield zlib.decompress(pdf[stream.end() : end].rstrip(b"\r\n"))
        except zlib.error:
            continue


def text_positions(path: Path):
    for data in decoded_streams(path):
        for match in re.finditer(rb"([-\d.]+) ([-\d.]+) Td \[\(((?:\\.|[^)])*)\)\]\s*TJ", data):
            try:
                label = decode_literal(match[3]).decode("utf-16-be")
            except UnicodeDecodeError:
                continue
            yield float(match[1]), float(match[2]), label


def verify_layout(path: Path, content: str) -> None:
    expected = {
        "delivery": ("納品書", "テスト受取人 様"),
        "delivery_separate": ("納品書", "テスト購入者 様", "配送先\nテスト受取人 様"),
        "delivery_international": ("納品書", "Alex Taylor 様"),
        "delivery_address_only": ("納品書", "テスト購入者 様"),
        "delivery_custom_recipient": ("納品書", "指定会社 御中", "指定名 様"),
        "delivery_literal_recipient": ("納品書", "A &amp; B 御中", "TEST &lt;X&gt; 様"),
        "delivery_shipping_date": ("納品書", "発送予定日：2026-12-30"),
        "delivery_no_shipping_date": ("納品書", "テスト受取人 様"),
        "delivery_invalid_shipping_date": ("納品書", "テスト受取人 様"),
        "estimate": ("見積書", "テスト購入者 様"),
        "receipt": ("領収書", "テスト購入者 様"),
        "long": ("LINE001", "LINE150"),
        "blank_lines": ("商品メッセージ：一行目\n二行目\n三行目",),
        "nested": ("配送メモ：通常, 追加, 最終",),
        "literal_options": ("A+B：CODE%20X", "割引メモ：10%25, C++", "文字メモ：&lt;TEST&gt; &amp; Co."),
        "inclusive": ("請求書", "テスト購入者 様", "内消費税\n100\n合計\n1,100", "10%対象 1,100（消費税 100）"),
        "many": ("検証明細001", "検証明細081", "内消費税\n8,100\n合計\n89,100"),
        "stamp_wide": ("印影検証株式会社", "検証用標準明細"),
        "stamp_exif": ("印影検証株式会社", "検証用標準明細"),
        "stamp_alpha": ("印影検証株式会社", "検証用標準明細"),
        "adjusted_tax": ("値引き・調整\n-200", "消費税\n80\n合計\n880", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_condition": ("内消費税\n100\n合計\n1,100", "10%対象 1,100（消費税 100）"),
        "legacy_rate": ("合計\n1,100", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_rounding": ("合計\n1,000", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_target": ("送料\n220", "合計\n1,320", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "partial_details": ("商品小計\n2,200", "合計\n2,200", "明細合計 1,100 と注文記録の商品小計が一致していません。"),
        "tax_snapshot": ("軽減税率対象", "内消費税\n80\n合計\n1,080", "8%対象 1,080（消費税 80）"),
        "tax_snapshot_missing": ("合計\n1,080", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_snapshot_conflict": ("合計\n1,080", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
    }[path.stem]
    if any(term not in content for term in expected):
        raise SystemExit(f"{path.name}: expected printable text not found")
    if path.stem in ("delivery_no_shipping_date", "delivery_invalid_shipping_date") and any(
        term in content for term in ("発送日：", "発送予定日：", "#none#", "2026-02-30")
    ):
        raise SystemExit(f"{path.name}: missing or invalid shipping date was printed")
    if path.stem in ("legacy_rounding", "legacy_target") and ("内消費税" in content or "%対象" in content):
        raise SystemExit(f"{path.name}: unverified historical tax calculation was printed")
    if path.stem in ("delivery", "delivery_custom_recipient") and "テスト購入者" in content:
        raise SystemExit(f"{path.name}: shipping recipient was replaced with the buyer")
    if path.stem == "delivery_custom_recipient" and "テスト受取人" in content:
        raise SystemExit(f"{path.name}: original recipient was printed with the custom recipient")
    if path.stem == "delivery_address_only" and "配送先" in content:
        raise SystemExit(f"{path.name}: empty delivery section was printed")
    private_fields = (
        "購入者専用住所", "配送先専用住所", "251-0052", "0466-00-1111", "0466-00-2222",
        "12 Sample Street", "Test City", "A1A 1A1", "Canada",
    )
    if any(field in content for field in private_fields):
        raise SystemExit(f"{path.name}: customer or delivery contact details were printed")
    if "販売者専用住所" not in content or "TEL 0466-00-3333" not in content:
        raise SystemExit(f"{path.name}: seller contact details are missing")
    if path.stem in ("adjusted_tax", "legacy_rate", "tax_snapshot_missing", "tax_snapshot_conflict") and re.search(r"\d+%対象|内消費税", content):
        raise SystemExit(f"{path.name}: incompatible tax breakdown was printed")
    if path.stem == "partial_details" and ("10%対象" in content or "内消費税" in content):
        raise SystemExit(f"{path.name}: tax breakdown from incomplete details was printed")
    if path.stem == "adjusted_tax" and "明細合計" in content:
        raise SystemExit(f"{path.name}: order adjustments incorrectly reported as missing details")

    positions = list(text_positions(path))
    if path.stem in ("stamp_wide", "stamp_exif", "stamp_alpha"):
        stamps = [
            tuple(map(float, match.groups()))
            for data in decoded_streams(path)
            for match in re.finditer(rb"([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm /I\d+ Do", data)
        ]
        company_x, company_y = next((x, y) for x, y, label in positions if label == "印影検証株式会社")
        item_y = next(y for _, y, label in positions if label == "検証用標準明細")
        if len(stamps) != 1:
            raise SystemExit(f"{path.name}: expected one stamp")
        width, height, stamp_x, stamp_y = stamps[0]
        expected_ratio = {"stamp_wide": 2000, "stamp_exif": 0.5, "stamp_alpha": 2}[path.stem]
        if path.stem == "stamp_alpha" and b"/SMask " not in path.read_bytes():
            raise SystemExit(f"{path.name}: stamp transparency is missing")
        if not (stamp_x > company_x and company_y <= stamp_y + height <= company_y + 8
                and stamp_y > item_y and abs(width / height / expected_ratio - 1) < 0.001):
            raise SystemExit(f"{path.name}: stamp is outside the company line or has the wrong aspect ratio")
    if path.stem == "long":
        markers = [(y, marker) for _, y, label in positions for marker in re.findall(r"LINE\d{3}", label)]
        expected_markers = [f"LINE{index:03d}" for index in range(1, 151)]
        if [marker for _, marker in markers] != expected_markers or not all(45 < y < 796 for y, _ in markers):
            raise SystemExit(f"{path.name}: long option includes missing, duplicate or off-page lines")
    if path.stem == "many":
        names = [(y, label) for _, y, label in positions if label.startswith("検証明細")]
        if [label for _, label in names] != [f"検証明細{n:03d}" for n in range(1, 82)] or not all(45 < y < 796 for y, _ in names):
            raise SystemExit(f"{path.name}: detail rows are missing, duplicated, or outside the printable area")
    if path.stem == "inclusive":
        headings = {label: x for x, _, label in positions if label in ("数量", "単価", "金額")}
        detail_y = next(y for _, y, label in positions if label == "検証用標準明細")
        amounts = [x for x, y, label in positions if y == detail_y and label in ("1", "1,100")]
        if len(amounts) != 3 or not (headings["数量"] <= amounts[0] < headings["単価"] <= amounts[1] < headings["金額"] <= amounts[2]):
            raise SystemExit(f"{path.name}: quantity, unit price or amount is outside its labeled column")


custom_template = "--custom" in sys.argv
layout = "--layout" in sys.argv
for filename in (arg for arg in sys.argv[1:] if arg not in ("--custom", "--layout")):
    path = Path(filename)
    raw = path.read_bytes()
    content = extract(path)
    if layout:
        if not raw.startswith(b"%PDF-") or not raw.rstrip().endswith(b"%%EOF"):
            raise SystemExit(f"{path.name}: invalid PDF")
        verify_layout(path, content)
        print(f"{path.name}: layout and printed values verified")
        continue
    title = next(
        (label for kind, label in (("receipt", "領収書"), ("mitumori", "見積書"), ("nohin", "納品書")) if kind in path.name),
        "請求書",
    )
    if custom_template:
        row_count = 81 if "multiple" in path.name else 1
        rate = 8 if "reduced" in path.name else 10
        subtotal = 1000 * row_count
        tax = 10 * rate * row_count
        expected = (
            title,
            "帳票テスト商品",
            "TEST-DOC-001",
            f"{rate}%対象",
            f"消費税\n{tax:,}\n合計\n{subtotal + tax:,}",
        )
        if rate == 8:
            expected += ("軽減税率対象",)
        if row_count == 81:
            names = [line for line in content.splitlines() if line.startswith("帳票テスト商品")]
            if names != ["帳票テスト商品"] + [f"帳票テスト商品{i}" for i in range(1, 81)]:
                raise SystemExit(f"{path.name}: item order, count or uniqueness is incorrect")
    elif "reduced" in path.name:
        expected = (title, "帳票テスト商品", "TEST-DOC-001", "8％対象", "8％消費税", "1,000", "80\n1,080")
        if title == "領収書":
            expected += ("¥1,080-",)
    else:
        expected = (title, "帳票テスト商品", "TEST-DOC-001", "消費税(10％)", "1,000", "100\n1,100")
        if title == "領収書":
            expected += ("¥1,100-",)
    missing = [term for term in expected if term not in content]
    if not raw.startswith(b"%PDF-") or b"%%EOF" not in raw[-32:] or missing:
        raise SystemExit(f"{path.name}: PDF or printed values invalid; missing={missing!r}")
    print(f"{path.name}: title, item, SKU, price, tax and total verified")
