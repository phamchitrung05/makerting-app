"""Unit & API tests cho Python Learning Engine (`/api/learning/*`)."""

from __future__ import annotations

from fastapi.testclient import TestClient

from app.main import create_app


def _make_client(monkeypatch) -> tuple[TestClient, dict[str, str]]:
    monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "test-learning-token")
    app = create_app()
    return TestClient(app), {"X-Internal-Token": "test-learning-token"}


def test_normalize_preserves_vietnamese_negation_converts_units_and_flags_price_risk(monkeypatch):
    client, headers = _make_client(monkeypatch)

    resp = client.post(
        "/api/learning/normalize",
        headers=headers,
        json={
            "items": [
                {
                    "id": 1,
                    "question": "  Tem tròn 5 cm có KHÔNG bị thấm nước không? ",
                    "answer": "Decal nhựa chịu nước tốt, không bong khi dán ly đá.",
                },
                {
                    "id": 2,
                    "question": "Tem 4x6cm giá bao nhiêu?",
                    "answer": "Anh giảm còn 22k cho đơn này và miễn phí thiết kế nhé.",
                },
                {
                    "id": 3,
                    "question": "In 1k tem thì mất bao lâu?",
                    "answer": "In 1k tem thường lấy trong 1 đến 2 ngày làm việc.",
                },
            ]
        },
    )
    assert resp.status_code == 200
    items = resp.json()["items"]
    assert len(items) == 3

    # Item 1: đổi 5 cm -> 50 mm, giữ nguyên dấu & từ phủ định, không bị cờ giá
    assert "50 mm" in items[0]["normalized_question"]
    assert "không" in items[0]["normalized_question"]
    assert items[0]["has_negation"] is True
    assert items[0]["dynamic_price_risk"] is False

    # Item 2: đổi 4x6cm -> 40x60 mm, bắt chặt rủi ro giá 22k + miễn phí thiết kế
    assert "40x60 mm" in items[1]["normalized_question"]
    assert items[1]["dynamic_price_risk"] is True
    assert len(items[1]["price_risk_reasons"]) >= 2

    # Item 3: "1k tem" là số lượng, không bị báo nhầm là giá tiền
    assert items[2]["dynamic_price_risk"] is False


def test_similarity_top_k_ranks_vectors_accurately(monkeypatch):
    client, headers = _make_client(monkeypatch)

    resp = client.post(
        "/api/learning/similarity",
        headers=headers,
        json={
            "query_vector": [1.0, 0.0, 0.0, 0.0],
            "top_k": 2,
            "min_score": 0.5,
            "candidates": [
                {"id": 10, "vector": [0.0, 1.0, 0.0, 0.0], "meta": {"type": "unrelated"}},
                {"id": 11, "vector": [0.95, 0.31, 0.0, 0.0], "meta": {"type": "close"}},
                {"id": 12, "vector": [1.0, 0.0, 0.0, 0.0], "meta": {"type": "exact"}},
            ],
        },
    )
    assert resp.status_code == 200
    matches = resp.json()["matches"]
    assert [m["id"] for m in matches] == [12, 11]
    assert matches[0]["score"] > 0.999


def test_pairwise_audit_detects_normalized_duplicates_vector_duplicates_and_price_risks(monkeypatch):
    client, headers = _make_client(monkeypatch)

    resp = client.post(
        "/api/learning/pairwise-audit",
        headers=headers,
        json={
            "min_similarity": 0.85,
            "items": [
                {"id": 1, "question": "Tem 5 cm chống nước không?", "answer": "Chống nước 100%", "vector": [1.0, 0.0, 0.0]},
                {"id": 2, "question": "Tem 50mm chống nước không?", "answer": "Có chống nước", "vector": [0.99, 0.1, 0.0]},
                {"id": 3, "question": "Decal nhựa gặp nước được không?", "answer": "Không thấm nước", "vector": [0.96, 0.25, 0.0]},
                {"id": 4, "question": "Giá 500 tem tròn?", "answer": "500 tem giá 220.000đ em nhé", "vector": [0.0, 0.0, 1.0]},
            ],
        },
    )
    assert resp.status_code == 200
    data = resp.json()
    assert data["total_scanned"] == 4
    # Cặp (1,2) khớp chuẩn hóa 5 cm == 50 mm; cặp (1,3) & (2,3) khớp vector > 0.85
    pair_ids = {(p["left_id"], p["right_id"]) for p in data["duplicate_pairs"]}
    assert (1, 2) in pair_ids
    assert (1, 3) in pair_ids
    # Item 4 bị bắt cờ giá động
    assert [r["id"] for r in data["price_risk_items"]] == [4]


def test_learning_endpoints_require_internal_token(monkeypatch):
    client, _ = _make_client(monkeypatch)
    resp = client.post("/api/learning/normalize", json={"items": []})
    assert resp.status_code == 401


def test_cluster_episodes_separates_clusters_preserves_noise_and_picks_representatives(monkeypatch):
    client, headers = _make_client(monkeypatch)

    episodes = [
        # Cụm 1 (4 box khác nhau): khách mới chưa có logo
        {"id": 1, "conversation_id": 10, "was_staff_corrected": False, "outcome": "unknown", "vector": [1.0, 0.0, 0.0, 0.0]},
        {"id": 2, "conversation_id": 11, "was_staff_corrected": True, "outcome": "won", "vector": [0.99, 0.05, 0.0, 0.0]},
        {"id": 3, "conversation_id": 12, "was_staff_corrected": False, "outcome": "lost", "vector": [0.98, 0.10, 0.0, 0.0]},
        {"id": 4, "conversation_id": 13, "was_staff_corrected": False, "outcome": "unknown", "vector": [0.97, 0.14, 0.0, 0.0]},
        # Cụm 2 (4 box khác nhau): khách gửi ảnh mờ đòi in liền
        {"id": 5, "conversation_id": 20, "was_staff_corrected": False, "outcome": "unknown", "vector": [0.0, 1.0, 0.0, 0.0]},
        {"id": 6, "conversation_id": 21, "was_staff_corrected": True, "outcome": "won", "vector": [0.04, 0.99, 0.0, 0.0]},
        {"id": 7, "conversation_id": 22, "was_staff_corrected": False, "outcome": "unknown", "vector": [0.08, 0.98, 0.0, 0.0]},
        {"id": 8, "conversation_id": 23, "was_staff_corrected": False, "outcome": "unknown", "vector": [0.12, 0.97, 0.0, 0.0]},
        # 1 ca ngoại lệ (noise)
        {"id": 9, "conversation_id": 99, "was_staff_corrected": False, "outcome": "unknown", "vector": [0.0, 0.0, 0.0, 1.0]},
    ]

    resp = client.post(
        "/api/learning/cluster",
        headers=headers,
        json={
            "episodes": episodes,
            "min_cluster_size": 3,
            "min_samples": 2,
            "max_per_conversation": 2,
            "max_representatives": 4,
        },
    )
    assert resp.status_code == 200
    data = resp.json()
    assert len(data["clusters"]) == 2
    assert data["noise_count"] == 1
    assert all(c["distinct_conversation_count"] == 4 for c in data["clusters"])

    # Ca ngoại lệ (#9) phải là noise (-1)
    by_id = {m["episode_id"]: m for m in data["members"]}
    assert by_id[9]["is_noise"] is True
    assert by_id[9]["cluster_label"] == -1
    # Ca nhân viên sửa AI (#2, #6) phải được chọn làm đại diện
    assert by_id[2]["is_representative"] is True
    assert by_id[6]["is_representative"] is True
