# Kế hoạch nâng cấp AI Tự học Q&A & Tình huống (v2 — Chuẩn Modular Monolith)

- **Ngày ban hành:** 27/12/2026
- **Kiến trúc chuẩn:** Laravel 12 Modular Monolith (`BACKEND_FOLDER_NAMING_STANDARD.md`), Python Engine dùng chung (`PYTHON_ENGINE_GUIDE.md`), Vue 3 + Vuexy.
- **Quyết định hạ tầng (đã chốt):**
  - Không dựng thêm PostgreSQL thứ 2 trên VPS nhỏ — lưu vector float32 nén trong bảng `ai_learning_vectors` bọc sau `VectorIndexContract` (sẵn sàng chuyển driver sang `pgvector` khi vượt ~50.000 vector).
  - Không cài PyTorch / embedding local trên VPS — dùng `CoreAiEmbeddingContract::embed()` qua API Gemini / OpenAI (0 MB RAM trên VPS).
  - Dùng `services/python-engine` (`/api/learning/*`) với `numpy` + `scikit-learn` nhẹ cho chuẩn hóa, lọc giá động, cosine Top-K và HDBSCAN (Pha 2).

## Nguyên tắc an toàn 4 lớp (Source of Truth)
1. **Trong đúng phiên chat hiện tại:** Thỏa thuận trực tiếp của Chủ shop / Nhân viên trong chính box đó được bảo toàn qua `ConversationWindowMemory` + `ConversationRollingSummaryService` (không lan sang khách khác).
2. **Mặc định toàn shop:** Dữ liệu sống từ Tool & Database (`Product`, tồn kho, `ImpositionQuoteTool`) và `Skill` luôn thắng 100%.
3. **Kho Tri thức chung (`ai_agent_knowledge_items`):** Chỉ chứa kiến thức bền vững đã qua duyệt. Mọi Q&A mới rút từ Zalo đi qua **Phòng chờ (`ai_knowledge_candidates`)** — chặn `ai_auto` tự xác minh và gắn cờ đỏ `DYNAMIC_PRICE_RISK` khi phát hiện mức giá / deal giảm giá riêng.
4. **Kinh nghiệm Tình huống (`ai_scenarios`, Pha 2):** Tách bảng riêng khỏi Q&A, chỉ mô tả cách ứng xử mềm (không chứa số tiền), bật/tắt độc lập theo từng Agent.

## Tiến độ 3 Pha
- **Pha 1 (Hoàn tất ✅):**
  - `T1.1` `CoreAiEmbeddingContract` + `GeminiDriver::embed()` & `OpenAiDriver::embed()`
  - `T1.2` Python Learning Engine (`/api/learning/normalize`, `/similarity`, `/pairwise-audit`) + `LearningEngineClient`
  - `T1.3` 4 bảng mới (`ai_knowledge_candidates`, `ai_knowledge_variants`, `ai_knowledge_evidences`, `ai_learning_vectors`) + `VectorIndexContract`
  - `T1.4` `QaCandidateAnalyzerService` + `QaCandidateReviewService` + chặn `ai_auto` & giá động trong `OmniInbox`
  - `T1.5` `StudioKnowledgeScorer` giữ từ phủ định + `StudioKnowledgeRepository` Hybrid Keyword/Variant/Vector
  - `T1.6` Tab "Phòng chờ duyệt Q&A & Quét kho cũ" trong `AiKnowledgeList.vue`
- **Pha 2 (Hoàn tất ✅):**
  - `T2.1` Python HDBSCAN Clustering (`services/python-engine/app/features/learning/services/clustering.py` + `POST /api/learning/cluster`) với cap theo hội thoại, giữ điểm nhiễu `-1`, chọn đại diện theo vai trò (`centroid`/`staff_corrected`/`mixed_outcome`/`boundary`)
  - `T2.2` 6 bảng mới (`ai_scenarios`, `ai_scenario_versions`, `ai_scenario_agent_bindings`, `ai_learning_episodes`, `ai_cluster_runs`, `ai_cluster_members`) + cột `ai_agents.scenarios_enabled` (mặc định `false`)
  - `T2.3` `EpisodeIngestionService` (ẩn danh PII, chống lặp `episode_hash`, vector hóa thuần `context_before + signals` — Zero Data Leakage) + trích xuất `episodes[]` trong `OmniInbox` trên queue riêng `ai_learning`
  - `T2.4` `ScenarioDiscoveryService` + `ScenarioLifecycleService` (versioning & rollback) + lệnh `php artisan ai-learning:discover-scenarios` chạy đêm `03:45`
  - `T2.5` `ScenarioMatcherService` (opt-in theo Agent, lọc loại trừ, tối đa 2 gợi ý mềm) tích hợp vào `AgentMemoryAssembler` + REST API `/scenarios/*`
  - `T2.6` Tab "Tình huống (Scenarios)" trong `AiKnowledgeList.vue` (`AiScenariosTab.vue`) + nút bật/tắt `scenarios_enabled` trên cấu hình Agent
- **Pha 3 (Hoàn tất ✅ — Kiểm chứng & Cổng chuyển đổi):**
  - `T3.1` 3 bảng đánh giá (`ai_learning_eval_cases`, `ai_learning_eval_runs`, `ai_learning_eval_results`) lưu bộ ca chuẩn, phiên Replay A/B & phiếu chấm điểm mù
  - `T3.2` Driver `PgvectorVectorIndexService` (chuyển 1 dòng `AI_LEARNING_VECTOR_DRIVER=pgvector`, fallback an toàn sang DB hiện tại) + `LearningHealthDiagnosticsService` đo ngưỡng 50.000 vector & 3 chốt kiểm tra an toàn
  - `T3.3` `LearningReplayEvaluatorService` so sánh song song Baseline (A) vs Candidate (B), trộn ngẫu nhiên `blind_order` để chấm mù, đo QA Recall@10, phát hiện vi phạm mẫu cấm / giá động & đề xuất `ready_to_expand` / `hold_or_rollback`
  - `T3.4` REST API `/learning-eval/*`, nút Rollback / Tắt khẩn cấp 1 chạm & lệnh `php artisan ai-learning:replay-eval`
  - `T3.5` Tab thứ 4 "Kiểm chứng A/B & Sức khỏe" (`AiLearningEvalTab.vue`) nhúng trong `AiKnowledgeList.vue`
  - `T3.6` Bộ kiểm thử nghiệm thu toàn diện (`AiLearningReplayEvalAndAcceptanceTest.php`) xác nhận an toàn 4 lớp, độ bền khi Python tắt và thu hồi nguồn ngay lập tức
