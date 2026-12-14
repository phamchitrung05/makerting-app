<?php

namespace Modules\OmniInbox\Services\Config;

use Modules\CoreAi\Models\AiModel;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải target Model AI (`CoreAi`) theo cấu hình
 * OmniInbox cho 3 luồng: chat/phân tích ngầm, sinh ảnh mockup và đọc ảnh
 * Vision (`AiModelTargetResolver`).
 * =====================================================================
 */
class AiModelTargetResolver
{
    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` cho luồng chat hoặc phân tích ngầm.
     *
     * @param  array<string, mixed>  $defaults
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveChatOrAnalysis(array $defaults, bool $analysisOnly = false): array
    {
        $chatModelId = isset($defaults['chat_ai_model_id']) && is_numeric($defaults['chat_ai_model_id'])
            ? (int) $defaults['chat_ai_model_id']
            : null;
        $analysisModelId = isset($defaults['analysis_ai_model_id']) && is_numeric($defaults['analysis_ai_model_id'])
            ? (int) $defaults['analysis_ai_model_id']
            : null;

        $selectedId = $analysisOnly
            ? ($analysisModelId ?: $chatModelId)
            : $chatModelId;

        return $this->lookupUsableAiModel($selectedId);
    }

    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` cho tool sinh ảnh mockup.
     *
     * @param  array<string, mixed>  $defaults
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveImage(array $defaults): array
    {
        $imageModelId = isset($defaults['image_ai_model_id']) && is_numeric($defaults['image_ai_model_id'])
            ? (int) $defaults['image_ai_model_id']
            : null;

        return $this->lookupUsableAiModel($imageModelId);
    }

    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` cho bước đọc ảnh Vision.
     *
     * @param  array<string, mixed>  $defaults
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveVision(array $defaults): array
    {
        $visionModelId = isset($defaults['vision_ai_model_id']) && is_numeric($defaults['vision_ai_model_id'])
            ? (int) $defaults['vision_ai_model_id']
            : null;

        return $this->lookupUsableAiModel($visionModelId, AiModel::CAP_VISION);
    }

    /**
     * CHỨC NĂNG: Tra bản ghi `AiModel` khả dụng + provider đang active từ `CoreAi`.
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function lookupUsableAiModel(?int $aiModelId, ?string $requiredCapability = null): array
    {
        $empty = ['model_db_id' => null, 'provider_key' => null, 'model_id' => null];
        if (! $aiModelId || $aiModelId <= 0 || ! class_exists(AiModel::class)) {
            return $empty;
        }

        try {
            /** @var ?AiModel $model */
            $model = AiModel::query()->usable()->with('provider')->find($aiModelId);
        } catch (Throwable) {
            return $empty;
        }

        if ($model === null || $model->provider === null || ! $model->provider->is_active) {
            return $empty;
        }

        if ($requiredCapability !== null && ! $model->hasCapability($requiredCapability)) {
            return $empty;
        }

        $providerKey = trim((string) $model->provider->key);
        $remoteModelId = trim((string) $model->remote_model_id);
        if ($providerKey === '' || $remoteModelId === '') {
            return $empty;
        }

        return [
            'model_db_id'  => (int) $model->id,
            'provider_key' => $providerKey,
            'model_id'     => $remoteModelId,
        ];
    }
}
