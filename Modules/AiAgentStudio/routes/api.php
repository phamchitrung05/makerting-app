<?php

use Illuminate\Support\Facades\Route;
use Modules\AiAgentStudio\Http\Controllers\AiAgentCatalogController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentExecutionController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentKnowledgeController;
use Modules\AiAgentStudio\Http\Controllers\AiAgentSkillController;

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
    Route::get('skills/options', [AiAgentSkillController::class, 'options'])
        ->middleware('permission:agent.view')->name('skills.options');
    Route::post('skills/sync', [AiAgentSkillController::class, 'sync'])
        ->middleware('permission:agent.manage')->name('skills.sync');
    Route::apiResource('skills', AiAgentSkillController::class)
        ->parameters(['skills' => 'ai_agent_skill'])
        ->middlewareFor('index', 'permission:agent.view')
        ->middlewareFor('show', 'permission:agent.view')
        ->middlewareFor('store', 'permission:agent.create')
        ->middlewareFor('update', 'permission:agent.manage')
        ->middlewareFor('destroy', 'permission:agent.manage');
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

    // Tra cứu chi tiết execution theo execution_id hoặc task_run_id.
    Route::get('executions/{identifier}', [AiAgentExecutionController::class, 'show'])
        ->middleware('permission:agent.view')->name('executions.show');
});
