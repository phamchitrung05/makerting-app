<?php

use Illuminate\Support\Facades\Route;
use Modules\AiAgentStudio\Http\Controllers\AiAgentCatalogController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentExecutionController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentKnowledgeController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentSkillController;
use Modules\AiAgentStudio\Http\Controllers\AiKnowledgeCandidateController;
use Modules\AiAgentStudio\Http\Controllers\AiLearningEvalController;
use Modules\AiAgentStudio\Http\Controllers\AiScenarioController;
use Modules\AiAgentStudio\Http\Controllers\AiResourcePreviewController;
use Modules\AiAgentStudio\Http\Controllers\AiSkillReadinessController;
use Modules\AiAgentStudio\Http\Controllers\AiSkillVersionController;

/*
 * =====================================================================
 * Route API module AiAgentStudio — prefix /api/v1/admin/ai-agent-studio
 * =====================================================================
 * RouteServiceProvider gắn middleware 'api' + prefix 'api' + name 'api.'.
 * Route tĩnh (tools, agents/options, agents/sync-presets) đặt TRƯỚC
 * apiResource để không bị route model binding `{ai_agent}` nuốt nhầm.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/ai-agent-studio')->name('ai-agent-studio.')->group(function () {
    // Metadata & Registry (static routes trước resource).
    Route::get('tools', [AiAgentCatalogController::class, 'tools'])
        ->middleware('permission:agent.view')->name('tools.index');
    Route::get('query-entities', [AiAgentCatalogController::class, 'queryEntities'])
        ->middleware('permission:agent.view')->name('query-entities.index');
    Route::get('query-entities/{key}', [AiResourcePreviewController::class, 'show'])
        ->middleware('permission:agent.view')->name('query-entities.show');
    Route::post('query-entities/{key}/preview', [AiResourcePreviewController::class, 'preview'])
        ->middleware('permission:agent.view')->name('query-entities.preview');
    Route::get('skills/options', [AiAgentSkillController::class, 'options'])
        ->middleware('permission:agent.view')->name('skills.options');
    Route::post('skills/sync', [AiAgentSkillController::class, 'sync'])
        ->middleware('permission:agent.manage')->name('skills.sync');
    Route::post('skills/validate', [AiSkillReadinessController::class, 'validateDependencies'])
        ->middleware('permission:agent.view')->name('skills.validate');
    Route::post('skills/impact', [AiSkillReadinessController::class, 'previewImpact'])
        ->middleware('permission:agent.view')->name('skills.impact');
    Route::apiResource('skills', AiAgentSkillController::class)
        ->parameters(['skills' => 'ai_agent_skill'])
        ->middlewareFor('index', 'permission:agent.view')
        ->middlewareFor('show', 'permission:agent.view')
        ->middlewareFor('store', 'permission:agent.create')
        ->middlewareFor('update', 'permission:agent.manage')
        ->middlewareFor('destroy', 'permission:agent.manage');
    Route::get('skills/{ai_agent_skill}/versions', [AiSkillVersionController::class, 'index'])
        ->middleware('permission:agent.view')->name('skills.versions.index');
    Route::post('skills/{ai_agent_skill}/rollback/{version}', [AiSkillVersionController::class, 'rollback'])
        ->whereNumber('version')
        ->middleware('permission:agent.manage')->name('skills.versions.rollback');
    Route::get('agents/options', [AiAgentCatalogController::class, 'options'])
        ->middleware('permission:agent.view')->name('agents.options');
    Route::post('agents/sync-presets', [AiAgentCatalogController::class, 'syncPresets'])
        ->middleware('permission:agent.manage')->name('agents.sync-presets');

    // Actions trên 1 Agent.
    Route::post('agents/{ai_agent}/duplicate', [AiAgentController::class, 'duplicate'])
        ->middleware('permission:agent.create')->name('agents.duplicate');
    Route::post('agents/{ai_agent}/run', [AiAgentController::class, 'run'])
        ->middleware('permission:agent.execute')->name('agents.run');
    Route::get('agents/{ai_agent}/executions', [AiAgentExecutionController::class, 'indexForAgent'])
        ->middleware('permission:agent.view')->name('agents.executions');
    Route::get('agents/{ai_agent}/skills/readiness', [AiSkillReadinessController::class, 'readinessForAgent'])
        ->middleware('permission:agent.view')->name('agents.skills.readiness');

    // CRUD chính cho bảng ai_agents.
    Route::apiResource('agents', AiAgentController::class)
        ->parameters(['agents' => 'ai_agent'])
        ->middlewareFor('index', 'permission:agent.view')
        ->middlewareFor('show', 'permission:agent.view')
        ->middlewareFor('store', 'permission:agent.create')
        ->middlewareFor('update', 'permission:agent.manage')
        ->middlewareFor('destroy', 'permission:agent.manage');

    // Kho Tri thức chung (static options trước apiResource).
    Route::get('knowledge/options', [AiAgentKnowledgeController::class, 'options'])
        ->middleware('permission:agent.view')->name('knowledge.options');
    Route::post('knowledge/{knowledge}/approve', [AiAgentKnowledgeController::class, 'approve'])
        ->middleware('permission:agent.manage')->name('knowledge.approve');
    Route::post('knowledge/{knowledge}/unapprove', [AiAgentKnowledgeController::class, 'unapprove'])
        ->middleware('permission:agent.manage')->name('knowledge.unapprove');
    Route::apiResource('knowledge', AiAgentKnowledgeController::class)
        ->parameters(['knowledge' => 'knowledge'])
        ->middlewareFor('index', 'permission:agent.view')
        ->middlewareFor('show', 'permission:agent.view')
        ->middlewareFor('store', 'permission:agent.create')
        ->middlewareFor('update', 'permission:agent.manage')
        ->middlewareFor('destroy', 'permission:agent.manage');

    // Phòng chờ duyệt Q&A & Quét rà soát kho cũ (Pha 1 AI Learning).
    Route::get('knowledge-candidates', [AiKnowledgeCandidateController::class, 'index'])
        ->middleware('permission:agent.view')->name('knowledge-candidates.index');
    Route::post('knowledge-candidates/ingest', [AiKnowledgeCandidateController::class, 'ingest'])
        ->middleware('permission:agent.create')->name('knowledge-candidates.ingest');
    Route::post('knowledge-candidates/audit-legacy', [AiKnowledgeCandidateController::class, 'auditLegacy'])
        ->middleware('permission:agent.view')->name('knowledge-candidates.audit-legacy');
    Route::post('knowledge-candidates/bulk-unapprove-legacy', [AiKnowledgeCandidateController::class, 'bulkUnapproveLegacy'])
        ->middleware('permission:agent.manage')->name('knowledge-candidates.bulk-unapprove-legacy');
    Route::post('knowledge-candidates/{candidate}/review', [AiKnowledgeCandidateController::class, 'review'])
        ->middleware('permission:agent.manage')->name('knowledge-candidates.review');

    // Thẻ Kinh nghiệm Tình huống & Khám phá cụm HDBSCAN (Pha 2 AI Learning).
    Route::get('scenarios', [AiScenarioController::class, 'index'])
        ->middleware('permission:agent.view')->name('scenarios.index');
    Route::post('scenarios', [AiScenarioController::class, 'store'])
        ->middleware('permission:agent.create')->name('scenarios.store');
    Route::post('scenarios/discover', [AiScenarioController::class, 'discover'])
        ->middleware('permission:agent.manage')->name('scenarios.discover');
    Route::match(['put', 'patch'], 'scenarios/{scenario}', [AiScenarioController::class, 'update'])
        ->middleware('permission:agent.manage')->name('scenarios.update');
    Route::post('scenarios/{scenario}/approve', [AiScenarioController::class, 'approve'])
        ->middleware('permission:agent.manage')->name('scenarios.approve');
    Route::post('scenarios/{scenario}/disable', [AiScenarioController::class, 'disable'])
        ->middleware('permission:agent.manage')->name('scenarios.disable');
    Route::post('scenarios/{scenario}/rollback/{version}', [AiScenarioController::class, 'rollback'])
        ->whereNumber('version')
        ->middleware('permission:agent.manage')->name('scenarios.rollback');
    Route::delete('scenarios/{scenario}', [AiScenarioController::class, 'destroy'])
        ->middleware('permission:agent.manage')->name('scenarios.destroy');

    // Kiểm chứng Replay A/B, Chấm điểm Mù, Rollback 1 chạm & Cổng pgvector (Pha 3 AI Learning).
    Route::get('learning-eval/health', [AiLearningEvalController::class, 'health'])
        ->middleware('permission:agent.view')->name('learning-eval.health');
    Route::get('learning-eval/cases', [AiLearningEvalController::class, 'listCases'])
        ->middleware('permission:agent.view')->name('learning-eval.cases.index');
    Route::post('learning-eval/cases', [AiLearningEvalController::class, 'storeCase'])
        ->middleware('permission:agent.create')->name('learning-eval.cases.store');
    Route::post('learning-eval/cases/seed-from-episodes', [AiLearningEvalController::class, 'seedCases'])
        ->middleware('permission:agent.manage')->name('learning-eval.cases.seed');
    Route::match(['put', 'patch'], 'learning-eval/cases/{case}', [AiLearningEvalController::class, 'updateCase'])
        ->middleware('permission:agent.manage')->name('learning-eval.cases.update');
    Route::delete('learning-eval/cases/{case}', [AiLearningEvalController::class, 'destroyCase'])
        ->middleware('permission:agent.manage')->name('learning-eval.cases.destroy');
    Route::get('learning-eval/runs', [AiLearningEvalController::class, 'listRuns'])
        ->middleware('permission:agent.view')->name('learning-eval.runs.index');
    Route::post('learning-eval/runs', [AiLearningEvalController::class, 'startRun'])
        ->middleware('permission:agent.manage')->name('learning-eval.runs.store');
    Route::get('learning-eval/runs/{run}', [AiLearningEvalController::class, 'showRun'])
        ->middleware('permission:agent.view')->name('learning-eval.runs.show');
    Route::post('learning-eval/results/{result}/verdict', [AiLearningEvalController::class, 'submitVerdict'])
        ->middleware('permission:agent.manage')->name('learning-eval.results.verdict');
    Route::post('learning-eval/scenarios/{scenario}/quick-rollback', [AiLearningEvalController::class, 'quickRollbackScenario'])
        ->middleware('permission:agent.manage')->name('learning-eval.scenarios.quick-rollback');

    // Tra cứu chi tiết execution theo execution_id hoặc task_run_id.
    Route::get('executions/{identifier}', [AiAgentExecutionController::class, 'show'])
        ->middleware('permission:agent.view')->name('executions.show');
});
