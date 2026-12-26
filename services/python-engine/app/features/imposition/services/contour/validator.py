"""
Bộ kiểm tra hình học đường bế cuối (Preflight & Geometry Validation — `validator.py`).

Đáp ứng trực tiếp mục 4.2 & bộ kiểm thử T06–T09 trong Malibu-Auto-Die-Cut-Plan:
1. Bảo vệ bước khớp Cubic Bezier (`fit_safe_bezier_subpaths`):
   - Đo khoảng cách Hausdorff giữa đường cong Bezier sau làm mượt và biên offset tham chiếu.
   - Chặn tình huống làm mượt gây tự cắt (`!is_valid`) hoặc ăn lẹm vào vùng hình in gốc (khi `offset >= 0`):
     tự động siết dung sai hoặc quay về đa giác biên an toàn.
2. Kiểm tra Preflight tổng thể (`validate_cutline_geometry`):
   - Lỗi chặn xuất (`blocking_errors`): đường rỗng/hở, tự cắt (self-intersection), trùng nét,
     hoặc chồng lấn giữa các đường dao khi `cut_mode = "split_objects"`.
   - Cảnh báo (`warnings`) kèm tọa độ `[x_mm, y_mm]` để Studio phóng thẳng tới vị trí lỗi:
     tách nhiều mảnh rời (`single_outer`), khe siêu sát/chạm điểm, cổ nối quá hẹp (`narrow_neck < min_neck_mm`),
     hình chạm sát mép ảnh gốc (`touches_image_edge`), và bế sát hình thiếu tràn lề.
"""

from __future__ import annotations

import re
from dataclasses import dataclass

import numpy as np
from shapely.geometry import LinearRing, MultiPolygon, Polygon
from shapely.ops import nearest_points, unary_union
from shapely.validation import explain_validity

from app.features.imposition.schemas.item import CutlineIssueOut, CutlineValidationOut
from app.features.imposition.services.contour.bezier_fit import (
    BezierSubpath,
    CubicSegment,
    fit_closed_contour_to_bezier,
    simplify_closed_polygon,
)

_COORD_RE = re.compile(r"\[(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\]")


@dataclass
class SafeBezierFitResult:
    subpaths: list[BezierSubpath]
    is_hole_flags: list[bool]
    max_hausdorff_mm: float
    fallback_applied: bool


def sample_bezier_subpath(sp: BezierSubpath, steps_per_segment: int = 12) -> list[tuple[float, float]]:
    """Lấy mẫu đường cong Cubic Bezier thành chuỗi tọa độ kín để kiểm tra hình học chính xác."""
    if not sp.segments:
        return []

    pts: list[tuple[float, float]] = [sp.start]
    curr = sp.start
    for seg in sp.segments:
        p0x, p0y = curr
        p1x, p1y = seg.cp1
        p2x, p2y = seg.cp2
        p3x, p3y = seg.end

        # Đoạn thẳng thuần → chỉ cần điểm cuối để giữ nhanh và chính xác
        dx = p3x - p0x
        dy = p3y - p0y
        chord = (dx * dx + dy * dy) ** 0.5
        if chord < 1e-6:
            continue

        d1 = abs((p1x - p0x) * dy - (p1y - p0y) * dx) / chord
        d2 = abs((p2x - p0x) * dy - (p2y - p0y) * dx) / chord
        if d1 < 0.005 and d2 < 0.005:
            pts.append((p3x, p3y))
        else:
            for k in range(1, steps_per_segment + 1):
                t = k / float(steps_per_segment)
                mt = 1.0 - t
                x = (mt**3) * p0x + 3.0 * (mt**2) * t * p1x + 3.0 * mt * (t**2) * p2x + (t**3) * p3x
                y = (mt**3) * p0y + 3.0 * (mt**2) * t * p1y + 3.0 * mt * (t**2) * p2y + (t**3) * p3y
                pts.append((x, y))
        curr = seg.end

    if sp.closed and len(pts) >= 2:
        if abs(pts[-1][0] - pts[0][0]) > 1e-4 or abs(pts[-1][1] - pts[0][1]) > 1e-4:
            pts.append(pts[0])

    return pts


def _polygon_to_linear_bezier(pts_mm: np.ndarray) -> BezierSubpath:
    """Chuyển đa giác kín sang `BezierSubpath` đoạn thẳng thuần (fallback an toàn giữ 100% topology)."""
    pts = simplify_closed_polygon(pts_mm, epsilon=0.04)
    n = len(pts)
    if n < 3:
        p0 = (round(float(pts[0][0]), 3), round(float(pts[0][1]), 3)) if n > 0 else (0.0, 0.0)
        return BezierSubpath(start=p0, segments=[], closed=True)

    segments: list[CubicSegment] = []
    for i in range(n):
        p0 = pts[i]
        p3 = pts[(i + 1) % n]
        c1 = p0 + (p3 - p0) / 3.0
        c2 = p0 + (p3 - p0) * (2.0 / 3.0)
        segments.append(
            CubicSegment(
                cp1=(round(float(c1[0]), 3), round(float(c1[1]), 3)),
                cp2=(round(float(c2[0]), 3), round(float(c2[1]), 3)),
                end=(round(float(p3[0]), 3), round(float(p3[1]), 3)),
            )
        )

    return BezierSubpath(
        start=(round(float(pts[0][0]), 3), round(float(pts[0][1]), 3)),
        segments=segments,
        closed=True,
    )


def _coords_to_polygon(coords: list[tuple[float, float]] | np.ndarray) -> Polygon | None:
    if len(coords) < 3:
        return None
    try:
        poly = Polygon(coords)
        if poly.is_empty:
            return None
        return poly
    except Exception:
        return None


def _build_artwork_union(artwork_polys_mm: list[np.ndarray]) -> Polygon | MultiPolygon | None:
    valid_polys: list[Polygon] = []
    for arr in artwork_polys_mm:
        p = _coords_to_polygon(arr)
        if p is not None:
            if not p.is_valid:
                p = p.buffer(0)
            if not p.is_empty and p.area > 1e-4:
                valid_polys.append(p)
    if not valid_polys:
        return None
    return unary_union(valid_polys)


def _check_bezier_quality(
    sp: BezierSubpath,
    ref_poly_mm: np.ndarray,
    *,
    is_hole: bool,
    offset_mm: float,
    max_error_mm: float,
    artwork_union: Polygon | MultiPolygon | None,
) -> tuple[bool, float]:
    """
    Trả về `(passes_guard, hausdorff_mm)`:
    - Không rỗng, không tự cắt (`is_valid`), khoảng cách Hausdorff trong ngưỡng cho phép.
    - Nếu `offset_mm >= 0.0` và là biên ngoài, đường sau làm mượt không được ăn lẹm vào hình gốc quá `0.08 mm`.
    """
    sampled = sample_bezier_subpath(sp, steps_per_segment=10)
    if len(sampled) < 4:
        return False, 999.0

    sampled_poly = _coords_to_polygon(sampled)
    ref_poly = _coords_to_polygon(ref_poly_mm)
    if sampled_poly is None or ref_poly is None:
        return False, 999.0

    try:
        sampled_ring = LinearRing(sampled)
        ref_ring = LinearRing(ref_poly_mm)
        hausdorff = float(sampled_ring.hausdorff_distance(ref_ring))
    except Exception:
        hausdorff = float(sampled_poly.hausdorff_distance(ref_poly))

    if not sampled_poly.is_valid:
        return False, hausdorff

    hausdorff_limit = max(max_error_mm * 2.5, 0.35)
    if hausdorff > hausdorff_limit:
        return False, hausdorff

    # Chống làm mượt ăn lẹm vào vùng hình gốc khi bế ngoài (`offset >= 0`)
    if not is_hole and offset_mm >= 0.0 and artwork_union is not None:
        # Chỉ kiểm tra phần hình gốc thực sự nằm trong biên tham chiếu này (tránh ảnh hưởng khi split_objects)
        ref_clean = ref_poly if ref_poly.is_valid else ref_poly.buffer(0)
        local_art = artwork_union.intersection(ref_clean.buffer(0.05))
        if not local_art.is_empty:
            # Cho phép sai số làm tròn hiển thị <= 0.08 mm
            intrusion = local_art.difference(sampled_poly.buffer(0.08))
            if not intrusion.is_empty and intrusion.area > 0.02:
                return False, hausdorff

    return True, hausdorff


def fit_safe_bezier_subpaths(
    normalized_contours_mm: list[np.ndarray],
    is_hole_flags: list[bool],
    *,
    max_error_mm: float = 0.18,
    offset_mm: float = 0.0,
    artwork_polys_mm: list[np.ndarray] | None = None,
) -> SafeBezierFitResult:
    """
    Khớp Cubic Bezier an toàn cho toàn bộ các vòng cắt:
    nếu làm mượt gây tự cắt hoặc ăn lẹm hình gốc, tự động siết sai số hoặc quay về biên đa giác gốc.
    """
    artwork_union = _build_artwork_union(artwork_polys_mm or []) if offset_mm >= 0.0 else None
    out_subpaths: list[BezierSubpath] = []
    out_holes: list[bool] = []
    max_hausdorff = 0.0
    fallback_applied = False

    for poly_mm, is_hole in zip(normalized_contours_mm, is_hole_flags):
        sp = fit_closed_contour_to_bezier(poly_mm, max_error_mm=max_error_mm)
        ok, h_dist = _check_bezier_quality(
            sp,
            poly_mm,
            is_hole=is_hole,
            offset_mm=offset_mm,
            max_error_mm=max_error_mm,
            artwork_union=artwork_union,
        )

        if not ok:
            # Thử siết dung sai làm mượt chặt hơn
            tight_err = max(0.04, max_error_mm * 0.35)
            sp_tight = fit_closed_contour_to_bezier(poly_mm, max_error_mm=tight_err)
            ok_tight, h_tight = _check_bezier_quality(
                sp_tight,
                poly_mm,
                is_hole=is_hole,
                offset_mm=offset_mm,
                max_error_mm=max_error_mm,
                artwork_union=artwork_union,
            )
            if ok_tight:
                sp = sp_tight
                h_dist = h_tight
                fallback_applied = True
            else:
                # Quay về biên đa giác tuyến tính an toàn để bảo toàn 100% topology và không ăn hình
                sp = _polygon_to_linear_bezier(poly_mm)
                _, h_dist = _check_bezier_quality(
                    sp,
                    poly_mm,
                    is_hole=is_hole,
                    offset_mm=offset_mm,
                    max_error_mm=max_error_mm,
                    artwork_union=artwork_union,
                )
                fallback_applied = True

        if sp.segments:
            out_subpaths.append(sp)
            out_holes.append(is_hole)
            if h_dist < 900.0:
                max_hausdorff = max(max_hausdorff, h_dist)

    return SafeBezierFitResult(
        subpaths=out_subpaths,
        is_hole_flags=out_holes,
        max_hausdorff_mm=round(max_hausdorff, 4),
        fallback_applied=fallback_applied,
    )


def _extract_invalid_point(poly: Polygon) -> tuple[float | None, float | None]:
    reason = explain_validity(poly)
    m = _COORD_RE.search(reason)
    if m:
        return round(float(m.group(1)), 3), round(float(m.group(2)), 3)
    try:
        pt = poly.representative_point()
        return round(float(pt.x), 3), round(float(pt.y), 3)
    except Exception:
        return None, None


def _point_xy(geom) -> tuple[float | None, float | None]:
    try:
        pt = geom.representative_point()
        return round(float(pt.x), 3), round(float(pt.y), 3)
    except Exception:
        return None, None


def _detect_edge_touches(processed_alpha: np.ndarray | None) -> list[str]:
    if processed_alpha is None or processed_alpha.size == 0:
        return []
    edges: list[str] = []
    if bool(np.any(processed_alpha[0, :] > 127)):
        edges.append("trên")
    if bool(np.any(processed_alpha[-1, :] > 127)):
        edges.append("dưới")
    if bool(np.any(processed_alpha[:, 0] > 127)):
        edges.append("trái")
    if bool(np.any(processed_alpha[:, -1] > 127)):
        edges.append("phải")
    return edges


def validate_cutline_geometry(
    subpaths: list[BezierSubpath],
    is_hole_flags: list[bool],
    *,
    cut_mode: str = "single_outer",
    offset_mm: float = 0.0,
    bleed_mm: float = 0.0,
    min_neck_mm: float = 1.5,
    max_hausdorff_mm: float = 0.0,
    bezier_fallback_applied: bool = False,
    processed_alpha: np.ndarray | None = None,
) -> CutlineValidationOut:
    """
    Chạy toàn bộ quy tắc kiểm tra Preflight cuối cùng trên đường bế Bezier đã hoàn thiện.
    Trả về `CutlineValidationOut` gồm `valid`, `warnings`, `blocking_errors` và tọa độ lỗi `(x_mm, y_mm)`.
    """
    warnings: list[CutlineIssueOut] = []
    blocking: list[CutlineIssueOut] = []

    outer_count = sum(1 for h in is_hole_flags if not h)
    hole_count = sum(1 for h in is_hole_flags if h)
    touched_edges = _detect_edge_touches(processed_alpha)
    touches_edge = len(touched_edges) > 0

    if not subpaths:
        blocking.append(
            CutlineIssueOut(
                code="EMPTY_CUTLINE",
                severity="blocking",
                message="Không tạo được đường bế nào từ vùng hình hiện tại.",
            )
        )
        return CutlineValidationOut(
            valid=False,
            path_count=0,
            outer_path_count=0,
            hole_path_count=0,
            max_hausdorff_mm=max_hausdorff_mm,
            bezier_fallback_applied=bezier_fallback_applied,
            touches_image_edge=touches_edge,
            warnings=warnings,
            blocking_errors=blocking,
        )

    sampled_polys: list[tuple[Polygon, bool]] = []
    for idx, (sp, is_hole) in enumerate(zip(subpaths, is_hole_flags)):
        if not sp.closed or not sp.segments:
            blocking.append(
                CutlineIssueOut(
                    code="OPEN_OR_EMPTY_PATH",
                    severity="blocking",
                    message=f"Đường bế #{idx + 1} bị hở hoặc rỗng, không thể xuất máy bế.",
                    x_mm=round(sp.start[0], 3),
                    y_mm=round(sp.start[1], 3),
                )
            )
            continue

        pts = sample_bezier_subpath(sp, steps_per_segment=12)
        poly = _coords_to_polygon(pts)
        if poly is None:
            blocking.append(
                CutlineIssueOut(
                    code="DEGENERATE_PATH",
                    severity="blocking",
                    message=f"Đường bế #{idx + 1} có diện tích bằng 0 hoặc suy biến.",
                    x_mm=round(sp.start[0], 3),
                    y_mm=round(sp.start[1], 3),
                )
            )
            continue

        if not poly.is_valid:
            ix, iy = _extract_invalid_point(poly)
            blocking.append(
                CutlineIssueOut(
                    code="SELF_INTERSECTING_PATH",
                    severity="blocking",
                    message=f"Đường bế #{idx + 1} bị tự cắt hoặc lỗi topology ({explain_validity(poly)}).",
                    x_mm=ix,
                    y_mm=iy,
                )
            )
            poly = poly.buffer(0)
            if poly.is_empty:
                continue
            if isinstance(poly, MultiPolygon):
                poly = max(poly.geoms, key=lambda g: g.area)

        if poly.area < 1e-4:
            blocking.append(
                CutlineIssueOut(
                    code="DEGENERATE_PATH",
                    severity="blocking",
                    message=f"Đường bế #{idx + 1} có diện tích bằng 0 hoặc suy biến.",
                    x_mm=round(sp.start[0], 3),
                    y_mm=round(sp.start[1], 3),
                )
            )
            continue

        sampled_polys.append((poly, is_hole))

    # 1. Phát hiện đường cắt trùng nét (duplicate paths — T09)
    for i in range(len(sampled_polys)):
        poly_a, _ = sampled_polys[i]
        for j in range(i + 1, len(sampled_polys)):
            poly_b, _ = sampled_polys[j]
            min_area = min(poly_a.area, poly_b.area)
            if min_area <= 1e-4:
                continue
            sym_diff = poly_a.symmetric_difference(poly_b).area
            if sym_diff <= 0.05 * min_area and poly_a.hausdorff_distance(poly_b) <= 0.2:
                px, py = _point_xy(poly_b)
                blocking.append(
                    CutlineIssueOut(
                        code="DUPLICATE_CUT_PATH",
                        severity="blocking",
                        message=f"Phát hiện 2 đường bế trùng lặp nhau (#{i + 1} và #{j + 1}); dao bế sẽ cắt đè 2 lần.",
                        x_mm=px,
                        y_mm=py,
                    )
                )

    outer_polys = [p for p, is_hole in sampled_polys if not is_hole]

    # 2. Kiểm tra tách mảnh rời (`single_outer`) hoặc chồng lấn đường dao (`split_objects`) — T06
    if len(outer_polys) > 1:
        if cut_mode == "split_objects":
            for i in range(len(outer_polys)):
                for j in range(i + 1, len(outer_polys)):
                    inter = outer_polys[i].intersection(outer_polys[j])
                    if not inter.is_empty and inter.area > 0.05:
                        ix, iy = _point_xy(inter)
                        blocking.append(
                            CutlineIssueOut(
                                code="OVERLAPPING_SPLIT_OBJECTS",
                                severity="blocking",
                                message="Hai đường bế rời đang chồng lấn lên nhau; hãy giảm offset hoặc chuyển sang chế độ gộp 1 tem.",
                                x_mm=ix,
                                y_mm=iy,
                            )
                        )
        else:
            min_gap = float("inf")
            gap_pt: tuple[float | None, float | None] = (None, None)
            for i in range(len(outer_polys)):
                for j in range(i + 1, len(outer_polys)):
                    d = float(outer_polys[i].distance(outer_polys[j]))
                    if d < min_gap:
                        min_gap = d
                        p1, p2 = nearest_points(outer_polys[i], outer_polys[j])
                        gap_pt = (round((p1.x + p2.x) * 0.5, 3), round((p1.y + p2.y) * 0.5, 3))

            if min_gap <= 0.25:
                warnings.append(
                    CutlineIssueOut(
                        code="POINT_TOUCH_OR_MICRO_GAP",
                        severity="warning",
                        message=(
                            f"Có {len(outer_polys)} mảnh bế nằm sát nhau/chạm điểm (khe hở ~{min_gap:.2f} mm), "
                            "dễ rách decal khi bóc. Nên tăng nhẹ offset hoặc bật đóng khe."
                        ),
                        x_mm=gap_pt[0],
                        y_mm=gap_pt[1],
                    )
                )
            else:
                warnings.append(
                    CutlineIssueOut(
                        code="MULTIPLE_DISCONNECTED_OUTERS",
                        severity="warning",
                        message=(
                            f"Đường bế đang tách thành {len(outer_polys)} mảnh rời "
                            f"(khoảng hở nhỏ nhất ~{min_gap:.2f} mm). Hãy tăng offset, tăng đóng khe, "
                            "hoặc chuyển sang chế độ bế rời từng đối tượng."
                        ),
                        x_mm=gap_pt[0],
                        y_mm=gap_pt[1],
                    )
                )

    # 3. Kiểm tra cổ nối quá hẹp (`narrow_neck < min_neck_mm`) — T07
    if min_neck_mm > 0.05:
        radius = min_neck_mm * 0.5
        for poly in outer_polys:
            eroded = poly.buffer(-radius, join_style="round")
            if eroded.is_empty:
                if poly.area >= 0.5:
                    px, py = _point_xy(poly)
                    warnings.append(
                        CutlineIssueOut(
                            code="NARROW_NECK",
                            severity="warning",
                            message=(
                                f"Vùng bế có độ dày nhỏ hơn ngưỡng an toàn {min_neck_mm:.1f} mm, "
                                "dễ bị rách hoặc bong decal khi lột."
                            ),
                            x_mm=px,
                            y_mm=py,
                        )
                    )
                continue

            if isinstance(eroded, MultiPolygon):
                significant_parts = [g for g in eroded.geoms if g.area >= 0.35]
                if len(significant_parts) >= 2:
                    # Tìm chính xác tọa độ giữa 2 nhánh bị đứt gãy bởi cổ hẹp
                    best_d = float("inf")
                    neck_pt: tuple[float | None, float | None] = (None, None)
                    for a_i in range(len(significant_parts)):
                        for b_i in range(a_i + 1, len(significant_parts)):
                            d = float(significant_parts[a_i].distance(significant_parts[b_i]))
                            if d < best_d:
                                best_d = d
                                p1, p2 = nearest_points(significant_parts[a_i], significant_parts[b_i])
                                neck_pt = (round((p1.x + p2.x) * 0.5, 3), round((p1.y + p2.y) * 0.5, 3))

                    warnings.append(
                        CutlineIssueOut(
                            code="NARROW_NECK",
                            severity="warning",
                            message=(
                                f"Phát hiện cổ nối mảnh hơn {min_neck_mm:.1f} mm (dễ rách khi bóc decal). "
                                "Nên tăng nhẹ offset hoặc bật đóng khe."
                            ),
                            x_mm=neck_pt[0],
                            y_mm=neck_pt[1],
                        )
                    )

    # 4. Cảnh báo hình gốc chạm sát mép khung ảnh — T08
    if touches_edge:
        edge_list = ", ".join(touched_edges)
        warnings.append(
            CutlineIssueOut(
                code="TOUCHES_IMAGE_EDGE",
                severity="warning",
                message=(
                    f"Nội dung ảnh gốc chạm sát mép ({edge_list}); "
                    "hãy kiểm tra xem hình có bị cắt cụt sẵn hay không."
                ),
            )
        )

    # 5. Cảnh báo bế sát hình nhưng chưa bật tràn lề (bleed)
    if abs(offset_mm) <= 0.05 and bleed_mm <= 0.01:
        warnings.append(
            CutlineIssueOut(
                code="MISSING_BLEED_AT_ZERO_OFFSET",
                severity="warning",
                message=(
                    "Đang bế sát mép hình (offset = 0 mm) nhưng tràn lề = 0 mm; "
                    "nên bật bleed (+1..2 mm) hoặc offset âm nhẹ nếu tem có nền màu."
                ),
            )
        )

    return CutlineValidationOut(
        valid=len(blocking) == 0,
        path_count=len(subpaths),
        outer_path_count=outer_count,
        hole_path_count=hole_count,
        max_hausdorff_mm=max_hausdorff_mm,
        bezier_fallback_applied=bezier_fallback_applied,
        touches_image_edge=touches_edge,
        warnings=warnings,
        blocking_errors=blocking,
    )
