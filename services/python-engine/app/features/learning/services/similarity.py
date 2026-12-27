"""Tính toán tương đồng vector (Cosine Top-K & quét cặp trùng kho cũ) bằng NumPy."""

from __future__ import annotations

import time
from typing import Any

import numpy as np

from app.features.learning.schemas import (
    CandidateVectorIn,
    PairwiseAuditItemIn,
    PairwiseDuplicatePairOut,
    PairwisePriceRiskOut,
    SimilarityMatchOut,
)
from app.features.learning.services.normalizer import detect_dynamic_price_risk, normalize_text


def _l2_normalize_matrix(mat: np.ndarray) -> np.ndarray:
    norms = np.linalg.norm(mat, axis=1, keepdims=True)
    safe_norms = np.where(norms > 1e-12, norms, 1.0)
    return mat / safe_norms


def search_top_k(
    query_vector: list[float],
    candidates: list[CandidateVectorIn],
    *,
    top_k: int = 10,
    min_score: float = 0.0,
) -> tuple[list[SimilarityMatchOut], float]:
    """Tìm Top-K ứng viên gần nhất theo cosine similarity (< 5 ms với 10.000 vector)."""
    t0 = time.perf_counter()
    if not candidates:
        return [], 0.0

    q = np.asarray(query_vector, dtype=np.float32)
    q_norm = float(np.linalg.norm(q))
    if q_norm <= 1e-12:
        return [], round((time.perf_counter() - t0) * 1000.0, 2)
    q = q / q_norm
    dim = q.shape[0]

    valid: list[CandidateVectorIn] = [c for c in candidates if len(c.vector) == dim]
    if not valid:
        return [], round((time.perf_counter() - t0) * 1000.0, 2)

    mat = np.asarray([c.vector for c in valid], dtype=np.float32)
    mat = _l2_normalize_matrix(mat)
    scores = mat @ q

    mask = np.where(scores >= float(min_score))[0]
    if mask.size == 0:
        return [], round((time.perf_counter() - t0) * 1000.0, 2)

    filtered_scores = scores[mask]
    k = min(int(top_k), mask.size)
    if k < mask.size:
        top_local = np.argpartition(-filtered_scores, k - 1)[:k]
        top_local = top_local[np.argsort(-filtered_scores[top_local])]
    else:
        top_local = np.argsort(-filtered_scores)

    matches: list[SimilarityMatchOut] = []
    for local_idx in top_local:
        idx = int(mask[int(local_idx)])
        cand = valid[idx]
        matches.append(
            SimilarityMatchOut(
                id=cand.id,
                score=round(float(scores[idx]), 6),
                meta=cand.meta,
            )
        )

    elapsed_ms = round((time.perf_counter() - t0) * 1000.0, 2)
    return matches, elapsed_ms


def audit_legacy_items(
    items: list[PairwiseAuditItemIn],
    *,
    min_similarity: float = 0.82,
    max_pairs: int = 200,
) -> tuple[list[PairwiseDuplicatePairOut], list[PairwisePriceRiskOut], float]:
    """
    Quét toàn bộ kho Q&A cũ (chỉ đọc):
    1. Phát hiện các mục chứa rủi ro giá động (`DYNAMIC_PRICE_RISK`).
    2. Phát hiện các cặp trùng văn bản chuẩn hóa hoặc gần giống theo cosine similarity.
    """
    t0 = time.perf_counter()
    if not items:
        return [], [], 0.0

    price_risks: list[PairwisePriceRiskOut] = []
    norm_questions: list[str] = []
    for it in items:
        norm_q = normalize_text(it.question)
        norm_questions.append(norm_q)
        is_risk, reasons = detect_dynamic_price_risk(it.question, it.answer)
        if is_risk:
            price_risks.append(PairwisePriceRiskOut(id=it.id, reasons=reasons))

    pairs_map: dict[tuple[int, int], PairwiseDuplicatePairOut] = {}

    # 1. So khớp chuẩn hóa chính xác (không cần vector vẫn bắt được câu trùng 100% khác khoảng trắng/cm-mm)
    by_norm: dict[str, list[int]] = {}
    for idx, norm_q in enumerate(norm_questions):
        if len(norm_q) >= 4:
            by_norm.setdefault(norm_q, []).append(items[idx].id)

    for ids in by_norm.values():
        if len(ids) < 2:
            continue
        for i in range(len(ids)):
            for j in range(i + 1, len(ids)):
                a, b = (ids[i], ids[j]) if ids[i] < ids[j] else (ids[j], ids[i])
                pairs_map[(a, b)] = PairwiseDuplicatePairOut(
                    left_id=a,
                    right_id=b,
                    similarity=1.0,
                    exact_normalized_match=True,
                )

    # 2. Quét ma trận cosine trên các mục đã có vector cùng số chiều
    vec_items = [it for it in items if it.vector and len(it.vector) >= 2]
    if len(vec_items) >= 2:
        dim = len(vec_items[0].vector or [])
        aligned = [it for it in vec_items if len(it.vector or []) == dim]
        if len(aligned) >= 2:
            mat = _l2_normalize_matrix(np.asarray([it.vector for it in aligned], dtype=np.float32))
            sim_matrix: Any = mat @ mat.T
            n = len(aligned)
            iu, ju = np.triu_indices(n, k=1)
            upper_scores = sim_matrix[iu, ju]
            hits = np.where(upper_scores >= float(min_similarity))[0]
            if hits.size > 0:
                order = hits[np.argsort(-upper_scores[hits])][:max_pairs]
                for h in order:
                    i_idx = int(iu[int(h)])
                    j_idx = int(ju[int(h)])
                    id_a = aligned[i_idx].id
                    id_b = aligned[j_idx].id
                    a, b = (id_a, id_b) if id_a < id_b else (id_b, id_a)
                    key = (a, b)
                    if key not in pairs_map:
                        pairs_map[key] = PairwiseDuplicatePairOut(
                            left_id=a,
                            right_id=b,
                            similarity=round(float(upper_scores[int(h)]), 6),
                            exact_normalized_match=False,
                        )

    sorted_pairs = sorted(
        pairs_map.values(),
        key=lambda p: (p.exact_normalized_match, p.similarity),
        reverse=True,
    )[:max_pairs]

    elapsed_ms = round((time.perf_counter() - t0) * 1000.0, 2)
    return sorted_pairs, price_risks, elapsed_ms
