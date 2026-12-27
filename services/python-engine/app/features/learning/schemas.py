"""Pydantic schemas cho `/api/learning/*` (Pha 1: normalize, similarity, pairwise-audit)."""

from __future__ import annotations

from pydantic import BaseModel, Field


class NormalizeItemIn(BaseModel):
    id: str | int | None = None
    question: str = ""
    answer: str = ""


class NormalizeBatchRequest(BaseModel):
    items: list[NormalizeItemIn] = Field(default_factory=list, max_length=500)


class NormalizeItemOut(BaseModel):
    id: str | int | None = None
    normalized_question: str
    normalized_answer: str
    has_negation: bool
    dynamic_price_risk: bool
    price_risk_reasons: list[str] = Field(default_factory=list)


class NormalizeBatchResponse(BaseModel):
    items: list[NormalizeItemOut]


class CandidateVectorIn(BaseModel):
    id: str | int
    vector: list[float] = Field(min_length=2)
    meta: dict | None = None


class SimilaritySearchRequest(BaseModel):
    query_vector: list[float] = Field(min_length=2)
    candidates: list[CandidateVectorIn] = Field(default_factory=list)
    top_k: int = Field(default=10, ge=1, le=100)
    min_score: float = Field(default=0.0, ge=-1.0, le=1.0)


class SimilarityMatchOut(BaseModel):
    id: str | int
    score: float
    meta: dict | None = None


class SimilaritySearchResponse(BaseModel):
    matches: list[SimilarityMatchOut]
    elapsed_ms: float


class PairwiseAuditItemIn(BaseModel):
    id: int
    question: str = ""
    answer: str = ""
    vector: list[float] | None = None


class PairwiseAuditRequest(BaseModel):
    items: list[PairwiseAuditItemIn] = Field(default_factory=list, max_length=2000)
    min_similarity: float = Field(default=0.82, ge=0.0, le=1.0)
    max_pairs: int = Field(default=200, ge=1, le=1000)


class PairwiseDuplicatePairOut(BaseModel):
    left_id: int
    right_id: int
    similarity: float
    exact_normalized_match: bool


class PairwisePriceRiskOut(BaseModel):
    id: int
    reasons: list[str]


class PairwiseAuditResponse(BaseModel):
    duplicate_pairs: list[PairwiseDuplicatePairOut]
    price_risk_items: list[PairwisePriceRiskOut]
    total_scanned: int
    elapsed_ms: float


class ClusterEpisodeIn(BaseModel):
    id: int
    conversation_id: int | None = None
    was_staff_corrected: bool = False
    outcome: str = "unknown"
    vector: list[float] = Field(min_length=2)


class ClusterRunRequest(BaseModel):
    episodes: list[ClusterEpisodeIn] = Field(default_factory=list, max_length=5000)
    min_cluster_size: int = Field(default=3, ge=2, le=50)
    min_samples: int = Field(default=2, ge=1, le=50)
    max_per_conversation: int = Field(default=3, ge=1, le=20)
    max_representatives: int = Field(default=5, ge=1, le=15)


class ClusterSummaryOut(BaseModel):
    cluster_label: int
    size: int
    distinct_conversation_count: int
    cohesion_score: float
    representative_episode_ids: list[int]


class ClusterMemberOut(BaseModel):
    episode_id: int
    cluster_label: int
    is_noise: bool
    membership_prob: float
    is_representative: bool
    representative_role: str | None = None


class ClusterRunResponse(BaseModel):
    algorithm: str
    clusters: list[ClusterSummaryOut]
    members: list[ClusterMemberOut]
    noise_count: int
    elapsed_ms: float
