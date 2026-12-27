"""APIRouter cho feature Learning (`/api/learning/*`)."""

from __future__ import annotations

from fastapi import APIRouter

from app.features.learning.schemas import (
    ClusterRunRequest,
    ClusterRunResponse,
    NormalizeBatchRequest,
    NormalizeBatchResponse,
    NormalizeItemOut,
    PairwiseAuditRequest,
    PairwiseAuditResponse,
    SimilaritySearchRequest,
    SimilaritySearchResponse,
)
from app.features.learning.services.clustering import cluster_episodes
from app.features.learning.services.normalizer import (
    detect_dynamic_price_risk,
    has_negation,
    normalize_text,
)
from app.features.learning.services.similarity import audit_legacy_items, search_top_k

router = APIRouter(tags=["learning"])


@router.post("/normalize", response_model=NormalizeBatchResponse)
def normalize_batch(payload: NormalizeBatchRequest) -> NormalizeBatchResponse:
    """Chuẩn hóa tiếng Việt + quy đổi đơn vị in ấn + phát hiện rủi ro giá động theo lô."""
    out: list[NormalizeItemOut] = []
    for item in payload.items:
        norm_q = normalize_text(item.question)
        norm_a = normalize_text(item.answer)
        is_risk, reasons = detect_dynamic_price_risk(item.question, item.answer)
        out.append(
            NormalizeItemOut(
                id=item.id,
                normalized_question=norm_q,
                normalized_answer=norm_a,
                has_negation=has_negation(item.question) or has_negation(item.answer),
                dynamic_price_risk=is_risk,
                price_risk_reasons=reasons,
            )
        )
    return NormalizeBatchResponse(items=out)


@router.post("/similarity", response_model=SimilaritySearchResponse)
def similarity_search(payload: SimilaritySearchRequest) -> SimilaritySearchResponse:
    """Tìm Top-K ứng viên tương đồng theo cosine similarity bằng NumPy."""
    matches, elapsed_ms = search_top_k(
        payload.query_vector,
        payload.candidates,
        top_k=payload.top_k,
        min_score=payload.min_score,
    )
    return SimilaritySearchResponse(matches=matches, elapsed_ms=elapsed_ms)


@router.post("/pairwise-audit", response_model=PairwiseAuditResponse)
def pairwise_audit(payload: PairwiseAuditRequest) -> PairwiseAuditResponse:
    """Quét rà soát kho Q&A cũ tìm cặp trùng/gần giống và các mục chứa giá động."""
    pairs, price_risks, elapsed_ms = audit_legacy_items(
        payload.items,
        min_similarity=payload.min_similarity,
        max_pairs=payload.max_pairs,
    )
    return PairwiseAuditResponse(
        duplicate_pairs=pairs,
        price_risk_items=price_risks,
        total_scanned=len(payload.items),
        elapsed_ms=elapsed_ms,
    )


@router.post("/cluster", response_model=ClusterRunResponse)
def cluster_learning_episodes(payload: ClusterRunRequest) -> ClusterRunResponse:
    """Phân cụm Episode bằng HDBSCAN trên vector đã chuẩn hóa L2 và chọn mẫu đại diện."""
    clusters, members, noise_count, algorithm, elapsed_ms = cluster_episodes(
        payload.episodes,
        min_cluster_size=payload.min_cluster_size,
        min_samples=payload.min_samples,
        max_per_conversation=payload.max_per_conversation,
        max_representatives=payload.max_representatives,
    )
    return ClusterRunResponse(
        algorithm=algorithm,
        clusters=clusters,
        members=members,
        noise_count=noise_count,
        elapsed_ms=elapsed_ms,
    )
