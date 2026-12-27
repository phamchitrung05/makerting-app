"""
Phân cụm tình huống liên box (Episode Clustering) bằng HDBSCAN trên vector đã chuẩn hóa L2.

Đặc điểm thiết kế:
- Nhận danh sách Episode (đã gắn `conversation_id`, `was_staff_corrected`, `outcome`, `vector`).
- Giới hạn tỷ trọng tối đa của từng `conversation_id` (`max_per_conversation`) trước khi phân cụm
  để 1 box khách chat dài không tự tạo thành cụm giả.
- Chạy `sklearn.cluster.HDBSCAN` (metric Euclidean trên vector L2 = tương đương Cosine), giữ nguyên
  điểm nhiễu (`cluster_id = -1`, KHÔNG ép ngoại lệ thành tình huống mới).
- Chọn bộ mẫu đại diện cho mỗi cụm: mẫu gần tâm nhất (`centroid`), mẫu vùng biên (`boundary`),
  ca nhân viên sửa AI (`staff_corrected`) và ca kết quả trái chiều (`mixed_outcome`).
"""

from __future__ import annotations

import time
from collections import defaultdict

import numpy as np

from app.features.learning.schemas import (
    ClusterEpisodeIn,
    ClusterMemberOut,
    ClusterSummaryOut,
)


def _l2_normalize(mat: np.ndarray) -> np.ndarray:
    norms = np.linalg.norm(mat, axis=1, keepdims=True)
    safe = np.where(norms > 1e-12, norms, 1.0)
    return mat / safe


def _cap_episodes_per_conversation(
    episodes: list[ClusterEpisodeIn],
    max_per_conversation: int,
) -> tuple[list[ClusterEpisodeIn], list[ClusterEpisodeIn]]:
    """Giữ tối đa `max_per_conversation` episode mỗi box Zalo (ưu tiên ca nhân viên sửa AI)."""
    if max_per_conversation <= 0:
        return episodes, []

    buckets: dict[int | None, list[ClusterEpisodeIn]] = defaultdict(list)
    for ep in episodes:
        buckets[ep.conversation_id].append(ep)

    kept: list[ClusterEpisodeIn] = []
    skipped: list[ClusterEpisodeIn] = []

    for conv_id, group in buckets.items():
        if conv_id is None:
            kept.extend(group)
            continue
        ordered = sorted(group, key=lambda e: (not e.was_staff_corrected, e.id))
        kept.extend(ordered[:max_per_conversation])
        skipped.extend(ordered[max_per_conversation:])

    return kept, skipped


def cluster_episodes(
    episodes: list[ClusterEpisodeIn],
    *,
    min_cluster_size: int = 3,
    min_samples: int = 2,
    max_per_conversation: int = 3,
    max_representatives: int = 5,
) -> tuple[list[ClusterSummaryOut], list[ClusterMemberOut], int, str, float]:
    """
    Phân cụm Episode bằng HDBSCAN và trích xuất mẫu đại diện cho từng cụm.
    Trả về: `(clusters, members, noise_count, algorithm_used, elapsed_ms)`.
    """
    t0 = time.perf_counter()
    if not episodes:
        return [], [], 0, "hdbscan", 0.0

    dim = len(episodes[0].vector)
    aligned = [ep for ep in episodes if len(ep.vector) == dim and dim >= 2]
    if not aligned:
        return [], [], 0, "hdbscan", round((time.perf_counter() - t0) * 1000.0, 2)

    kept, capped = _cap_episodes_per_conversation(aligned, max_per_conversation)
    n = len(kept)

    if n < max(2, min_cluster_size):
        members = [
            ClusterMemberOut(
                episode_id=ep.id,
                cluster_label=-1,
                is_noise=True,
                membership_prob=0.0,
                is_representative=False,
                representative_role=None,
            )
            for ep in aligned
        ]
        return [], members, len(aligned), "insufficient_samples", round((time.perf_counter() - t0) * 1000.0, 2)

    mat = _l2_normalize(np.asarray([ep.vector for ep in kept], dtype=np.float32))

    algorithm = "hdbscan"
    try:
        from sklearn.cluster import HDBSCAN  # type: ignore[import-untyped]

        eff_min_cluster = max(2, min(int(min_cluster_size), n))
        eff_min_samples = max(1, min(int(min_samples), eff_min_cluster))
        model = HDBSCAN(
            min_cluster_size=eff_min_cluster,
            min_samples=eff_min_samples,
            metric="euclidean",
            cluster_selection_method="eom",
        )
        labels_arr = model.fit_predict(mat)
        probs_raw = getattr(model, "probabilities_", None)
        probs_arr = np.asarray(probs_raw, dtype=np.float32) if probs_raw is not None else np.where(labels_arr >= 0, 1.0, 0.0)
    except Exception:
        # Dự phòng khi môi trường chưa cài scikit-learn: gom nhóm đồ thị cosine chặt (>= 0.86)
        algorithm = "cosine_graph_fallback"
        labels_arr, probs_arr = _cosine_graph_fallback(mat, min_cluster_size=max(2, int(min_cluster_size)))

    grouped_indices: dict[int, list[int]] = defaultdict(list)
    for idx, lbl in enumerate(labels_arr.tolist()):
        grouped_indices[int(lbl)].append(idx)

    rep_roles: dict[int, str] = {}
    clusters_out: list[ClusterSummaryOut] = []

    for cluster_label in sorted(k for k in grouped_indices.keys() if k >= 0):
        indices = grouped_indices[cluster_label]
        cluster_vecs = mat[indices]
        centroid = np.mean(cluster_vecs, axis=0)
        c_norm = float(np.linalg.norm(centroid))
        if c_norm > 1e-12:
            centroid = centroid / c_norm

        sims = cluster_vecs @ centroid
        order_by_center = np.argsort(-sims)

        chosen: list[tuple[int, str]] = []
        chosen_set: set[int] = set()

        # 1. Mẫu gần tâm cụm nhất (`centroid`)
        for pos in order_by_center[:2]:
            gi = indices[int(pos)]
            if gi not in chosen_set:
                chosen.append((gi, "centroid"))
                chosen_set.add(gi)

        # 2. Ca nhân viên từng sửa câu AI (`staff_corrected`)
        for gi in indices:
            if len(chosen) >= max_representatives:
                break
            if kept[gi].was_staff_corrected and gi not in chosen_set:
                chosen.append((gi, "staff_corrected"))
                chosen_set.add(gi)

        # 3. Ca có outcome trái chiều (`mixed_outcome`)
        outcomes_seen = {kept[gi].outcome for gi in chosen_set if kept[gi].outcome}
        for gi in indices:
            if len(chosen) >= max_representatives:
                break
            oc = kept[gi].outcome
            if oc and oc != "unknown" and oc not in outcomes_seen and gi not in chosen_set:
                chosen.append((gi, "mixed_outcome"))
                chosen_set.add(gi)
                outcomes_seen.add(oc)

        # 4. Mẫu vùng biên (`boundary`) để LLM nhận rõ giới hạn / trường hợp loại trừ
        if len(chosen) < max_representatives and len(order_by_center) >= 3:
            boundary_gi = indices[int(order_by_center[-1])]
            if boundary_gi not in chosen_set:
                chosen.append((boundary_gi, "boundary"))
                chosen_set.add(boundary_gi)

        for gi, role in chosen:
            rep_roles[kept[gi].id] = role

        distinct_convs = {kept[gi].conversation_id for gi in indices if kept[gi].conversation_id is not None}
        clusters_out.append(
            ClusterSummaryOut(
                cluster_label=cluster_label,
                size=len(indices),
                distinct_conversation_count=len(distinct_convs) if distinct_convs else len(indices),
                cohesion_score=round(float(np.mean(sims)), 4),
                representative_episode_ids=[kept[gi].id for gi, _ in chosen],
            )
        )

    members_out: list[ClusterMemberOut] = []
    noise_count = 0
    for idx, ep in enumerate(kept):
        lbl = int(labels_arr[idx])
        is_noise = lbl < 0
        if is_noise:
            noise_count += 1
        role = rep_roles.get(ep.id)
        members_out.append(
            ClusterMemberOut(
                episode_id=ep.id,
                cluster_label=lbl,
                is_noise=is_noise,
                membership_prob=round(float(probs_arr[idx]), 4),
                is_representative=role is not None,
                representative_role=role,
            )
        )

    # Các episode bị cắt bớt do vượt ngưỡng 1 box -> đánh dấu nhiễu (không làm lệch cụm)
    for ep in capped:
        noise_count += 1
        members_out.append(
            ClusterMemberOut(
                episode_id=ep.id,
                cluster_label=-1,
                is_noise=True,
                membership_prob=0.0,
                is_representative=False,
                representative_role=None,
            )
        )

    elapsed_ms = round((time.perf_counter() - t0) * 1000.0, 2)
    return clusters_out, members_out, noise_count, algorithm, elapsed_ms


def _cosine_graph_fallback(mat: np.ndarray, *, min_cluster_size: int, threshold: float = 0.86) -> tuple[np.ndarray, np.ndarray]:
    """Fallback connected-components cosine chặt khi môi trường chưa cài scikit-learn."""
    n = mat.shape[0]
    sim = mat @ mat.T
    visited = [False] * n
    labels = np.full(n, -1, dtype=int)
    probs = np.zeros(n, dtype=np.float32)
    next_lbl = 0

    for i in range(n):
        if visited[i]:
            continue
        stack = [i]
        comp: list[int] = []
        visited[i] = True
        while stack:
            cur = stack.pop()
            comp.append(cur)
            neighbors = np.where(sim[cur] >= threshold)[0]
            for nb in neighbors.tolist():
                if not visited[nb]:
                    visited[nb] = True
                    stack.append(nb)
        if len(comp) >= min_cluster_size:
            for idx in comp:
                labels[idx] = next_lbl
                probs[idx] = 1.0
            next_lbl += 1

    return labels, probs
