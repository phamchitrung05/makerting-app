"""
Chuẩn hóa văn bản Q&A tiếng Việt cho xưởng in và phát hiện rủi ro giá động (`DYNAMIC_PRICE_RISK`).

Nguyên tắc bắt buộc:
- Giữ nguyên dấu tiếng Việt và toàn bộ từ phủ định (`không`, `ko`, `chưa`, `đừng`, `tránh`...).
- Quy đổi các đơn vị đo in ấn tương đương (VD: `5 cm` -> `50 mm`, `4.2cm` -> `42 mm`) để tăng độ khớp.
- Bắt chặt các dấu hiệu báo giá cứng / deal giảm giá riêng (`22k`, `30.000đ`, `giảm còn`, `miễn phí thiết kế`...)
  để không bao giờ lọt giá động vào Kho Tri thức chung và mâu thuẫn với `Product`/Tool.
"""

from __future__ import annotations

import re
import unicodedata

_WHITESPACE_RE = re.compile(r"\s+", re.UNICODE)
_CM_RE = re.compile(r"(?<!\d)(\d+(?:[.,]\d+)?)\s*cm\b", re.IGNORECASE)
_MM_RE = re.compile(r"(?<!\d)(\d+(?:[.,]\d+)?)\s*mm\b", re.IGNORECASE)
_M_SIZE_RE = re.compile(r"(?<!\d)(\d+(?:[.,]\d+)?)\s*[x×\*]\s*(\d+(?:[.,]\d+)?)\s*cm\b", re.IGNORECASE)

_NEGATION_RE = re.compile(
    r"(?<!\w)(?:không|ko|k\b|khong|chưa|chua|đừng|dung|tránh|tranh|cấm|cam|miễn|hết|ngưng)(?!\w)",
    re.IGNORECASE | re.UNICODE,
)

# Các mẫu phát hiện giá cụ thể / ưu đãi / deal giảm giá riêng theo phiên chat
_PRICE_AMOUNT_RE = re.compile(
    r"(?<!\d)(?:\d{1,3}(?:[.,]\d{3})+\s*(?:đ|d|vnđ|vnd)?|\d+(?:[.,]\d+)?\s*(?:k|nghìn|ngàn|tr|triệu|đ|vnđ|vnd)(?:/\s*(?:tờ|cái|con|tem|sp|bộ|chiếc|hộp|túi))?)(?!\w)",
    re.IGNORECASE | re.UNICODE,
)
_DISCOUNT_PHRASE_PATTERNS: list[tuple[re.Pattern[str], str]] = [
    (re.compile(r"(?:giảm|bớt|fix|ưu\s*đãi|chiết\s*khấu|sale)\s+(?:còn|xuống|cho|riêng|thêm|\d+)", re.IGNORECASE | re.UNICODE), "Thỏa thuận giảm giá / chiết khấu riêng"),
    (re.compile(r"(?:miễn\s*phí|free)\s*(?:thiết\s*kế|tk|ship|giao\s*hàng|vận\s*chuyển)", re.IGNORECASE | re.UNICODE), "Cam kết miễn phí thiết kế / vận chuyển"),
    (re.compile(r"(?:giá\s*riêng|giá\s*ưu\s*đãi|giá\s*khách\s*quen|để\s*em\s*giá|tính\s*chị\s*giá|báo\s*giá\s*nhanh)", re.IGNORECASE | re.UNICODE), "Báo giá ưu đãi theo từng khách"),
]


def _format_mm(val: float) -> str:
    rounded = round(val, 2)
    if abs(rounded - round(rounded)) < 1e-6:
        return str(int(round(rounded)))
    return f"{rounded:g}"


def normalize_text(raw: str) -> str:
    """Chuẩn hóa Unicode NFC, khoảng trắng và quy đổi đơn vị cm -> mm (giữ nguyên dấu & phủ định)."""
    if not raw:
        return ""

    text = unicodedata.normalize("NFC", raw).strip()
    if not text:
        return ""

    # Quy đổi cặp kích thước "4x6cm" / "4 x 6 cm" -> "40x60 mm"
    def _replace_pair_cm(match: re.Match[str]) -> str:
        w = float(match.group(1).replace(",", ".")) * 10.0
        h = float(match.group(2).replace(",", ".")) * 10.0
        return f"{_format_mm(w)}x{_format_mm(h)} mm"

    text = _M_SIZE_RE.sub(_replace_pair_cm, text)

    # Quy đổi đơn lẻ "5cm" / "4.2 cm" -> "50 mm" / "42 mm"
    def _replace_single_cm(match: re.Match[str]) -> str:
        val = float(match.group(1).replace(",", ".")) * 10.0
        return f"{_format_mm(val)} mm"

    text = _CM_RE.sub(_replace_single_cm, text)

    # Chuẩn hóa "50mm" -> "50 mm"
    def _replace_mm(match: re.Match[str]) -> str:
        val = float(match.group(1).replace(",", "."))
        return f"{_format_mm(val)} mm"

    text = _MM_RE.sub(_replace_mm, text)
    text = _WHITESPACE_RE.sub(" ", text)

    return text.lower()


def has_negation(text: str) -> bool:
    """Kiểm tra câu có chứa từ phủ định tiếng Việt hay không."""
    return bool(_NEGATION_RE.search(text or ""))


def detect_dynamic_price_risk(question: str, answer: str) -> tuple[bool, list[str]]:
    """
    Phát hiện Q&A chứa con số giá cụ thể, deal giảm giá riêng hoặc cam kết free thiết kế/ship.
    Trả về `(is_risk, reasons)` để chặn ở Phòng chờ và không làm mâu thuẫn bảng giá `Product`.
    """
    reasons: list[str] = []
    answer_clean = (answer or "").strip()
    combined = f"{question or ''} {answer_clean}".strip()

    if answer_clean and _PRICE_AMOUNT_RE.search(answer_clean):
        matches = [m.group(0).strip() for m in _PRICE_AMOUNT_RE.finditer(answer_clean)][:3]
        # Loại trừ trường hợp chỉ là số lượng kiểu "1k tem" khi không đi kèm từ giá/tiền/đồng
        filtered = [
            m for m in matches
            if not (m.lower().endswith("k") and re.search(rf"{re.escape(m)}\s*(?:tem|cái|con|tờ|hộp|túi|sp)\b", answer_clean, re.IGNORECASE))
        ]
        if filtered:
            reasons.append(f"Câu trả lời chứa mức giá cụ thể ({', '.join(filtered)})")

    for pattern, label in _DISCOUNT_PHRASE_PATTERNS:
        if pattern.search(combined) and label not in reasons:
            reasons.append(label)

    return (len(reasons) > 0, reasons)
