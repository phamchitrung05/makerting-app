<?php

namespace Modules\CoreAi\Contracts;

use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tạo vector ngữ nghĩa (Embedding) thuộc tầng
 * `CoreAi`, tách riêng theo Interface Segregation để không phá vỡ các
 * stub test chỉ mock `CoreAiGatewayContract`.
 * =====================================================================
 */
interface CoreAiEmbeddingContract
{
    /**
     * CHỨC NĂNG: Tạo vector ngữ nghĩa (Embedding) theo lô cho 1 hoặc nhiều văn bản.
     * INPUT : AiEmbeddingRequest $req.
     * OUTPUT: AiEmbeddingResponse (mảng vectors đã chuẩn hóa L2).
     * EXCEPTION: \Modules\CoreAi\Exceptions\AiGatewayException.
     */
    public function embed(AiEmbeddingRequest $req): AiEmbeddingResponse;
}
