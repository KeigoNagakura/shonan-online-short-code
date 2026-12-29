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
    fragments = []
    for data in decoded_streams(path):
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
            # Even a newline byte can be part of the compressed checksum.
            yield zlib.decompress(pdf[stream.end() : end])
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


def verify_reference_layout(path: Path, content: str) -> None:
    mixed = path.parent.name == "mixed"
    titles = {"mitumori": "見積書", "bill": "請求書", "nohin": "納品書", "receipt": "領収書"}
    expected = [
        titles[path.stem], "株式会社サンプル商事\n御中", "山田 太郎 様",
        "湘南サンプル菓子店\n株式会社湘南サンプル",
        "00001000", "SKU\n商品\n単価\n数量\n金額(円)", "SAMPLE-003",
        "商品合計\n3,150", "送料\n550", "代引手数料\n0",
    ]
    if path.stem == "receipt":
        expected.append("下記、正に領収いたしました。")
    if path.stem == "bill":
        expected.append("お振込先：サンプル銀行")
    if path.stem == "nohin":
        expected.append("納品明細は下記のとおりです。")
    if mixed:
        expected.extend([
            "総合計金額\n4,025", "（10%対象\n1,450\n10%消費税\n145）\n（8%対象\n2,250\n8%消費税\n180）",
            "SAMPLE-002（※）", "SAMPLE-003（※）", "（※）は軽減税率対象",
        ])
    else:
        expected.extend(["総合計金額\n4,070", "（10%対象\n3,700\n10%消費税\n370）"])
        if "8%対象" in content or "（※）" in content:
            raise SystemExit(f"{path.name}: unexpected reduced tax line or marker")
    if missing := [term for term in expected if term not in content]:
        raise SystemExit(f"{path.name}: missing reference fields: {missing}")
    if "https://" in content or b"/URI (https://shop.example.invalid/)" in path.read_bytes():
        raise SystemExit(f"{path.name}: unexpected store URL")
    if "備考：" in content or "sosc-documents-fixture-20261020" in content:
        raise SystemExit(f"{path.name}: order note was printed")
    positions = {label: (x, y) for x, y, label in text_positions(path)}
    company_x, company_y = positions["株式会社サンプル商事"]
    buyer_x, buyer_y = positions["山田 太郎 様"]
    seller_x, seller_y = positions["株式会社湘南サンプル"]
    stamps = [
        tuple(map(float, match.groups()))
        for stream in decoded_streams(path)
        for match in re.finditer(rb"([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm /I\d+ Do", stream)
    ]
    if len(stamps) != 1:
        raise SystemExit(f"{path.name}: expected one stamp")
    _, stamp_height, stamp_x, stamp_y = stamps[0]
    if not (company_x == buyer_x < seller_x < stamp_x and buyer_y < company_y
            and positions["湘南サンプル菓子店"][1] > seller_y
            and positions["SKU"][1] < stamp_y < seller_y < stamp_y + stamp_height + 8):
        raise SystemExit(f"{path.name}: incorrect buyer, seller, stamp or detail position")
    # Compare first-page positions in millimetres from the top of the reference A4 form.
    baselines_mm = {
        "御中": 62.9,
        "山田 太郎 様": 75.4,
        "株式会社湘南サンプル": 72.0,
        "SKU": 123.0,
        "SAMPLE-001": 128.7,
        "商品合計": 174.5,
        "総合計金額": 200.5,
        "（10%対象": 212.8,
    }
    if mixed:
        baselines_mm["（※）は軽減税率対象"] = 223.5
    for label, expected_y in baselines_mm.items():
        actual_y = 297 - positions[label][1] * 25.4 / 72
        if abs(actual_y - expected_y) > 1.6:
            raise SystemExit(f"{path.name}: {label} baseline {actual_y:.1f} mm; expected {expected_y:.1f} mm")
    if abs(positions["御中"][0] * 25.4 / 72 - 93.1) > 0.6:
        raise SystemExit(f"{path.name}: company honorific is outside its reference column")


def verify_layout(path: Path, content: str) -> None:
    expected = {
        "delivery": ("納品書", "テスト受取人 様"),
        "delivery_separate": ("納品書", "テスト購入者 様", "配送先\nテスト受取人 様"),
        "delivery_international": ("納品書", "Alex Taylor 様"),
        "delivery_address_only": ("納品書", "テスト購入者 様"),
        "delivery_custom_recipient": ("納品書", "指定会社\n御中", "指定名 様"),
        "delivery_literal_recipient": ("納品書", "A &amp; B\n御中", "TEST &lt;X&gt; 様"),
        "delivery_shipping_date": ("納品書", "納品明細は下記のとおりです。", "発送予定日：2026-12-30"),
        "delivery_no_shipping_date": ("納品書", "テスト受取人 様"),
        "delivery_invalid_shipping_date": ("納品書", "テスト受取人 様"),
        "estimate": ("見積書", "テスト購入者 様"),
        "receipt": ("領収書", "テスト購入者 様", "下記、正に領収いたしました。"),
        "long": ("LINE001", "LINE150"),
        "blank_lines": ("商品メッセージ：一行目\n二行目\n三行目",),
        "nested": ("配送メモ：通常, 追加, 最終",),
        "literal_options": ("A+B：CODE%20X", "割引メモ：10%25, C++", "文字メモ：&lt;TEST&gt; &amp; Co."),
        "literal_sku": ("SKU&amp;001\n検証用標準明細 A&amp;B\n仕様 X&amp;Y", "SKU&001\n照合用商品 A&B\n仕様 X&Y", "総合計金額\n2,200"),
        "inclusive": ("請求書", "テスト購入者 様", "内消費税\n100\n総合計金額\n1,100", "（10%対象\n1,100\n10%消費税\n100）"),
        "column_limits": ("999,999\n1\n999,999", "41,841\n239\n9,999,999", "総合計金額\n10,999,998"),
        "large_column_values": ("1,000,000\n1\n1,000,000", "41,841\n240\n10,041,840", "総合計金額\n11,041,840"),
        "long_order_number": ("請求書", "印字重複検証サイト名", "検証用標準明細"),
        "many": ("検証明細001", "検証明細081", "内消費税\n8,100\n総合計金額\n89,100"),
        "many_long_order_number": ("検証明細001", "検証明細081", "内消費税\n8,100\n総合計金額\n89,100"),
        "summary_page_break": ("検証明細011", "商品合計\n12,100", "総合計金額\n12,100", "（10%対象\n12,100\n10%消費税\n1,100）"),
        "literal_order_number": ("No.\nWEB&amp;001", "検証明細011", "総合計金額\n12,100"),
        "stamp_wide": ("印影検証株式会社", "検証用標準明細"),
        "stamp_exif": ("印影検証株式会社", "検証用標準明細"),
        "stamp_alpha": ("印影検証株式会社", "検証用標準明細"),
        "adjusted_tax": ("値引き・調整\n-200", "消費税\n80\n総合計金額\n880", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_condition": ("内消費税\n100\n総合計金額\n1,100", "（10%対象\n1,100\n10%消費税\n100）"),
        "legacy_rate": ("総合計金額\n1,100", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_rate_fractional": ("総合計金額\n1,100", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_rate_negative": ("総合計金額\n1,100", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_rounding": ("総合計金額\n1,000", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "legacy_target": ("送料\n220", "総合計金額\n1,320", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "partial_details": ("商品合計\n2,200", "総合計金額\n2,200", "明細合計 1,100 と注文記録の商品合計が一致していません。"),
        "tax_snapshot": ("TEST-101（※）", "（※）は軽減税率対象", "内消費税\n80\n総合計金額\n1,080", "（8%対象\n1,080\n8%消費税\n80）"),
        "tax_snapshot_missing": ("総合計金額\n1,080", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_snapshot_conflict": ("総合計金額\n1,080", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_snapshot_reduced_fractional": ("総合計金額\n1,080", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_snapshot_free": ("TEST-101（※）", "（8%対象\n0\n8%消費税\n0）", "（※）は軽減税率対象", "総合計金額\n0"),
        "tax_snapshot_free_missing_rate": ("総合計金額\n0", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_snapshot_free_no_store_rate": ("総合計金額\n0", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_saved_subtotals": ("総合計金額\n1,630", "（10%対象\n550\n10%消費税\n50）", "（8%対象\n1,080\n8%消費税\n80）"),
        "tax_saved_subtotal_malformed": ("総合計金額\n1,630", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_saved_discount_malformed": ("総合計金額\n1,630", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_saved_inclusive_conflict": ("総合計金額\n1,630", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_saved_subtotals_conflict": ("総合計金額\n1,630", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
        "tax_saved_amounts": ("消費税\n141", "総合計金額\n1,771", "（10%対象\n550\n10%消費税\n55）", "（8%対象\n1,080\n8%消費税\n86）"),
        "tax_saved_amounts_conflict": ("消費税\n141", "総合計金額\n1,771", "税率別内訳は、注文時の金額と照合できなかったため表示していません。"),
    }[path.stem]
    expected += ("No.", "SKU\n商品\n単価\n数量\n金額(")
    if path.stem not in ("long_order_number", "many_long_order_number", "literal_order_number"):
        expected += ("No.\n00000000",)
    option_text = content.replace("\n", " ") if path.stem == "literal_options" else content
    if any(term not in (content if "\n" in term else option_text) for term in expected):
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
    if "販売者専用住所" not in content or "TEL：0466-00-3333" not in content:
        raise SystemExit(f"{path.name}: seller contact details are missing")
    if path.stem in ("adjusted_tax", "legacy_rate", "tax_snapshot_missing", "tax_snapshot_conflict") and re.search(r"\d+%対象|内消費税", content):
        raise SystemExit(f"{path.name}: incompatible tax breakdown was printed")
    if path.stem in (
        "legacy_rate_fractional", "legacy_rate_negative", "tax_snapshot_reduced_fractional",
        "tax_snapshot_free_missing_rate", "tax_snapshot_free_no_store_rate",
        "tax_saved_subtotals_conflict", "tax_saved_amounts_conflict", "tax_saved_inclusive_conflict",
        "tax_saved_subtotal_malformed", "tax_saved_discount_malformed",
    ) and re.search(r"\d+%対象|内消費税|（※）", content):
        raise SystemExit(f"{path.name}: unverified tax breakdown was printed")
    if path.stem == "partial_details" and ("10%対象" in content or "内消費税" in content):
        raise SystemExit(f"{path.name}: tax breakdown from incomplete details was printed")
    if path.stem == "adjusted_tax" and "明細合計" in content:
        raise SystemExit(f"{path.name}: order adjustments incorrectly reported as missing details")

    positions = list(text_positions(path))
    if path.stem == "long_order_number":
        seller_y = next(y for _, y, label in positions if label == "印字重複検証サイト名")
        number_rows = [(y, label) for x, y, label in positions if x > 420 and re.fullmatch(r"[AB0-9]{5,}", label)]
        if ("".join(label for _, label in number_rows) != "AB12345678" * 10
                or min(y for y, _ in number_rows) - seller_y < 10):
            raise SystemExit(f"{path.name}: long order number is incomplete or too close to the seller name")
    numeric_rows = {
        "column_limits": (("999,999", "1", "999,999"), ("41,841", "239", "9,999,999")),
        "large_column_values": (("1,000,000", "1", "1,000,000"), ("41,841", "240", "10,041,840")),
    }
    if path.stem in numeric_rows:
        for product, (price, quantity, total) in zip(("検証用標準明細", "金額桁数検証"), numeric_rows[path.stem]):
            row_y = next(y for _, y, label in positions if label == product)
            amounts = [label for _, y, label in positions if y == row_y and label in (price, quantity, total)]
            if amounts != [price, quantity, total]:
                raise SystemExit(f"{path.name}: numeric columns wrap or leave their row")
    if path.stem == "summary_page_break":
        labels = ("商品合計", "総合計金額", "（10%対象")
        summary_y = [next(y for _, y, text in positions if text == label) for label in labels]
        if not (0 < summary_y[0] - summary_y[1] < 85 and 0 < summary_y[1] - summary_y[2] < 65):
            raise SystemExit(f"{path.name}: totals and taxes were split across pages")
    if path.stem in ("stamp_wide", "stamp_exif", "stamp_alpha"):
        stamps = [
            tuple(map(float, match.groups()))
            for data in decoded_streams(path)
            for match in re.finditer(rb"([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm /I\d+ Do", data)
        ]
        seller_x, seller_y = next((x, y) for x, y, label in positions if label == "印影検証株式会社")
        address_x, address_y = next((x, y) for x, y, label in positions if label == "販売者専用住所")
        item_y = next(y for _, y, label in positions if label == "検証用標準明細")
        if len(stamps) != 1:
            raise SystemExit(f"{path.name}: expected one stamp")
        width, height, stamp_x, stamp_y = stamps[0]
        expected_ratio = {"stamp_wide": 2000, "stamp_exif": 0.5, "stamp_alpha": 2}[path.stem]
        if path.stem == "stamp_alpha" and b"/SMask " not in path.read_bytes():
            raise SystemExit(f"{path.name}: stamp transparency is missing")
        address_is_clear = address_y < stamp_y or address_x + len("販売者専用住所") * 9 < stamp_x
        if not (stamp_x > seller_x and address_is_clear
                and stamp_y < seller_y + 13 and stamp_y + height >= seller_y
                and stamp_y > item_y and abs(width / height / expected_ratio - 1) < 0.001):
            raise SystemExit(f"{path.name}: stamp is outside the seller name block or has the wrong aspect ratio")
    if path.stem == "long":
        markers = [(y, marker) for _, y, label in positions for marker in re.findall(r"LINE\d{3}", label)]
        expected_markers = [f"LINE{index:03d}" for index in range(1, 151)]
        if [marker for _, marker in markers] != expected_markers or not all(45 < y < 796 for y, _ in markers):
            raise SystemExit(f"{path.name}: long option includes missing, duplicate or off-page lines")
    if path.stem in ("many", "many_long_order_number"):
        names = [(y, label) for _, y, label in positions if label.startswith("検証明細")]
        if [label for _, label in names] != [f"検証明細{n:03d}" for n in range(1, 82)] or not all(45 < y < 796 for y, _ in names):
            raise SystemExit(f"{path.name}: detail rows are missing, duplicated, or outside the printable area")
    if path.stem in ("many", "many_long_order_number", "summary_page_break", "literal_order_number", "long"):
        order_number = {
            "many_long_order_number": "AB12345678" * 10,
            "literal_order_number": "WEB&amp;001",
        }.get(path.stem, "00000000")
        pages = re.findall(r"(?m)^\d+ / (\d+)$", content)
        headers = re.findall(r"(?m)^請求書\nNo\. ([^\n]+)$", content)
        if not pages or len(pages) != int(pages[0]) or headers != [order_number] * (len(pages) - 1):
            raise SystemExit(f"{path.name}: continuation pages must identify their document and order")
    if path.stem == "inclusive":
        headings = {label: x for x, _, label in positions if label in ("数量", "単価") or label.startswith("金額(")}
        detail_y = next(y for _, y, label in positions if label == "検証用標準明細")
        amounts = [x for x, y, label in positions if y == detail_y and label in ("1", "1,100")]
        if len(amounts) != 3 or not (headings["単価"] <= amounts[0] < headings["数量"] <= amounts[1] < next(x for label, x in headings.items() if label.startswith("金額(")) <= amounts[2]):
            raise SystemExit(f"{path.name}: quantity, unit price or amount is outside its labeled column")


custom_template = "--custom" in sys.argv
layout = "--layout" in sys.argv
reference_layout = "--reference-layout" in sys.argv
for filename in (arg for arg in sys.argv[1:] if arg not in ("--custom", "--layout", "--reference-layout")):
    path = Path(filename)
    raw = path.read_bytes()
    content = extract(path)
    if layout or reference_layout:
        if not raw.startswith(b"%PDF-") or not raw.rstrip().endswith(b"%%EOF"):
            raise SystemExit(f"{path.name}: invalid PDF")
        (verify_reference_layout if reference_layout else verify_layout)(path, content)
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
            f"消費税\n{tax:,}\n総合計金額\n{subtotal + tax:,}",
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
