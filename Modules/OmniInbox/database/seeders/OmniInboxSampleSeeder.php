<?php

namespace Modules\OmniInbox\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Seeder tạo dữ liệu hội thoại mẫu cho OmniInbox ở local.
 * =====================================================================
 *
 * Dùng để kiểm thử giao diện Live Chat, hiệu ứng cuộn/tin nhắn mới, gộp
 * hội thoại đa kênh theo SĐT chuẩn hóa (`phone_normalized`), bản nháp AI
 * chờ duyệt (`ai_draft`), cờ cần hỗ trợ (`needs_human_attention`) và
 * các tin nhắn từ khách (`customer`) / AI (`ai_auto`) / nhân viên (`staff`).
 *
 * Chỉ chạy thủ công qua `--class` (không gắn vào migrate tự động), hoàn toàn
 * an toàn không ảnh hưởng dữ liệu thật trên VPS.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): khởi tạo kênh dự phòng (nếu local chưa có) và 5 hội thoại mẫu.
 * - resolveSampleChannels(): tái sử dụng kênh FB/Zalo đang có hoặc tạo mới.
 * - sampleConversationDefinitions(): định nghĩa kịch bản hội thoại đa kênh.
 * - seedConversationThread(): chèn contact, conversation và messages idempotent.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không có (đọc kênh sẵn có trong `inbox_channels`).
 * - OUTPUT: Tạo 5 cuộc hội thoại mẫu (4 FB/Zalo, gồm 1 cặp trùng SĐT gộp đa kênh).
 * =====================================================================
 */
class OmniInboxSampleSeeder extends Seeder
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp 5 cuộc hội thoại mẫu kèm lịch sử tin nhắn đầy đủ cho local.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void.
     * SIDE EFFECT: ghi idempotent vào `inbox_channels`, `inbox_contacts`,
     *              `inbox_conversations`, `inbox_messages`.
     * =====================================================================
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            [$fbChannel, $zaloChannel] = $this->resolveSampleChannels();

            foreach ($this->sampleConversationDefinitions($fbChannel, $zaloChannel) as $item) {
                $this->seedConversationThread($item);
            }
        });
    }

    /**
     * CHỨC NĂNG: Lấy kênh Facebook Messenger & Zalo OA sẵn có hoặc tạo bản mẫu nếu trống.
     *
     * @return array{0: InboxChannel, 1: InboxChannel}
     */
    private function resolveSampleChannels(): array
    {
        $fb = InboxChannel::query()
            ->where('platform', InboxPlatform::FacebookMessenger->value)
            ->orderBy('id')
            ->first();

        if ($fb === null) {
            $fb = InboxChannel::query()->create([
                'code'                => 'fb-sample-local',
                'platform'            => InboxPlatform::FacebookMessenger->value,
                'auth_type'           => ChannelAuthType::Token->value,
                'external_channel_id' => 'sample_fb_page_001',
                'name'                => 'Malibu Print Fanpage (Sample)',
                'default_ai_mode'     => ConversationAiMode::AiAuto->value,
                'status'              => ChannelStatus::Active->value,
            ]);
        }

        $zalo = InboxChannel::query()
            ->where('platform', InboxPlatform::ZaloOa->value)
            ->orderBy('id')
            ->first();

        if ($zalo === null) {
            $zalo = InboxChannel::query()->create([
                'code'                => 'zalo-sample-local',
                'platform'            => InboxPlatform::ZaloOa->value,
                'auth_type'           => ChannelAuthType::OAuth->value,
                'external_channel_id' => 'sample_zalo_oa_001',
                'name'                => 'Malibu Print Zalo OA (Sample)',
                'default_ai_mode'     => ConversationAiMode::AiAuto->value,
                'status'              => ChannelStatus::Active->value,
            ]);
        }

        return [$fb, $zalo];
    }

    /**
     * CHỨC NĂNG: Chèn 1 luồng hội thoại mẫu (bỏ qua tạo tin nhắn nếu đã seed trước đó).
     *
     * @param  array<string, mixed>  $def
     */
    private function seedConversationThread(array $def): void
    {
        /** @var InboxChannel $channel */
        $channel = $def['channel'];
        $contactData = $def['contact'];
        $convData = $def['conversation'];
        $messages = $def['messages'];

        $contact = InboxContact::query()->updateOrCreate(
            [
                'inbox_channel_id' => $channel->id,
                'external_user_id' => $contactData['external_user_id'],
            ],
            [
                'platform'     => $channel->platform,
                'display_name' => $contactData['display_name'],
                'phone'        => $contactData['phone'],
                'email'        => $contactData['email'] ?? null,
                'address'      => $contactData['address'] ?? null,
                'notes'        => $contactData['notes'] ?? null,
                'last_seen_at' => now()->subMinutes($def['last_seen_minutes'] ?? 5),
            ],
        );

        $lastMsg = end($messages) ?: null;
        $lastCustomerAt = null;
        foreach (array_reverse($messages) as $m) {
            if ($m['direction'] === MessageDirection::Inbound->value) {
                $lastCustomerAt = now()->subMinutes($m['minutes_ago']);
                break;
            }
        }

        $conversation = InboxConversation::query()->firstOrCreate(
            [
                'inbox_channel_id' => $channel->id,
                'inbox_contact_id' => $contact->id,
            ],
            [
                'status'                     => $convData['status'],
                'ai_mode'                    => $convData['ai_mode'],
                'unread_count'               => $convData['unread_count'],
                'needs_human_attention'      => $convData['needs_human_attention'],
                'escalation_reason'          => $convData['escalation_reason'] ?? null,
                'last_message_preview'       => $lastMsg ? mb_substr((string) $lastMsg['content'], 0, 120) : null,
                'last_message_at'            => $lastMsg ? now()->subMinutes($lastMsg['minutes_ago']) : now(),
                'last_customer_message_at'   => $lastCustomerAt,
                'pending_ai_draft_text'      => $convData['pending_ai_draft_text'] ?? null,
                'pending_ai_draft_meta_json' => $convData['pending_ai_draft_meta_json'] ?? null,
                'context_json'               => $convData['context_json'] ?? [],
                'outcome'                    => $convData['outcome'] ?? 'pending',
            ],
        );

        if ($conversation->messages()->exists()) {
            return;
        }

        foreach ($messages as $idx => $msg) {
            $sentAt = now()->subMinutes($msg['minutes_ago']);

            InboxMessage::query()->create([
                'conversation_id'     => $conversation->id,
                'direction'           => $msg['direction'],
                'sender_type'         => $msg['sender_type'],
                'external_message_id' => "sample_{$conversation->id}_{$idx}",
                'message_type'        => MessageType::Text->value,
                'content'             => $msg['content'],
                'attachments_json'    => [],
                'delivery_status'     => MessageDeliveryStatus::Sent->value,
                'sent_at'             => $sentAt,
                'created_at'          => $sentAt,
                'updated_at'          => $sentAt,
            ]);
        }
    }

    /**
     * CHỨC NĂNG: Kịch bản 5 hội thoại mẫu đa nền tảng để kiểm thử UI & animation.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sampleConversationDefinitions(InboxChannel $fb, InboxChannel $zalo): array
    {
        return [
            // 1. Hội thoại dài 14 tin nhắn (FB) + trùng SĐT với hội thoại 2 (Zalo) để test cuộn mượt & gộp kênh
            [
                'channel'           => $fb,
                'last_seen_minutes' => 2,
                'contact'           => [
                    'external_user_id' => 'sample_fb_minh_anh_01',
                    'display_name'     => 'Chị Minh Anh (Boutique)',
                    'phone'            => '0909 111 222',
                    'email'            => 'minhanh.boutique@example.test',
                    'address'          => '45 Lê Văn Sỹ, Phường 13, Quận 3, TP.HCM',
                    'notes'            => 'Khách quen hay đặt túi giấy kraft + tem nhãn logo vàng đồng.',
                ],
                'conversation'      => [
                    'status'                => ConversationStatus::Open->value,
                    'ai_mode'               => ConversationAiMode::AiAuto->value,
                    'unread_count'          => 2,
                    'needs_human_attention' => false,
                    'outcome'               => 'escalated',
                    'context_json'          => [
                        'smart_replies' => [
                            'Dạ bên em giữ đúng file ép kim của đợt trước, chị chốt 1.000 túi nha?',
                            'Em gửi chị bảng giá chiết khấu 10% cho đơn từ 1.000 túi ạ.',
                        ],
                        'tasks' => [
                            ['id' => 1, 'title' => 'Kiểm tra lại file vector logo Minh Anh Boutique', 'done' => true],
                            ['id' => 2, 'title' => 'Lên đơn sản xuất 1.000 túi kraft quai xoắn', 'done' => false],
                        ],
                    ],
                ],
                'messages'          => [
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 190, 'content' => 'Chào shop, bên mình muốn đặt lại mẫu túi giấy đợt tháng trước á.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 188, 'content' => 'Dạ chào chị Minh Anh! Em đã kiểm tra thông tin mẫu túi kraft in logo bên mình rồi ạ. Đợt này chị dự kiến in khoảng bao nhiêu túi để em báo giá ưu đãi cho mình nha?'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 170, 'content' => 'Chắc tầm 1.000 túi size 25x35x10cm nha em, mà giấy dày hơn đợt trước một chút được không?'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 169, 'content' => 'Dạ được ạ! Mình nâng lên định lượng Kraft Nhật 250gsm thì form túi đứng cực kỳ chắc chắn và sang hơn nhiều.'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 150, 'content' => 'Giá 1.000 túi Kraft 250gsm ép kim logo 1 mặt bao nhiêu vậy em?'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::Staff->value,    'minutes_ago' => 145, 'content' => 'Dạ đơn 1.000 túi Kraft 250gsm ép kim 1 mặt bên em giữ nguyên giá khách thân thiết là 6.800đ/túi, miễn phí làm khuôn ép kim mới cho chị luôn ạ.'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 120, 'content' => 'Ok giá ổn đó em. Thời gian in mất mấy ngày xong? Thứ 6 tuần sau chị khai trương chi nhánh mới.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::Staff->value,    'minutes_ago' => 118, 'content' => 'Dạ kịp thoải mái chị ơi! In & gia công 4 ngày làm việc, thứ 4 bên em giao tận nơi Q.3 trước khai trương 2 ngày cho chị kiểm hàng.'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 85,  'content' => 'Tuyệt vời, cho chị thêm 2.000 tem dán miệng hộp tròn đường kính 4cm nữa nhé.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 83,  'content' => 'Dạ em đã ghi chú thêm 2.000 tem decal giấy Kraft cắt bế demi đường kính 4cm đồng bộ với túi ạ!'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 45,  'content' => 'SĐT nhận hàng vẫn số cũ của chị: 0909 111 222 nha, địa chỉ 45 Lê Văn Sỹ Q.3.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 44,  'content' => 'Dạ vâng, em đã cập nhật chính xác SĐT 0909111222 và địa chỉ 45 Lê Văn Sỹ, Q.3 vào hồ sơ rồi ạ.'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 5,   'content' => 'Chị vừa nhắn thêm kích thước hộp bên Zalo OA của shop á, em check giúp chị xem có khớp màu không nhé!'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 2,   'content' => 'Với gửi cho chị số tài khoản cọc luôn nha.'],
                ],
            ],

            // 2. Hội thoại Zalo OA cùng SĐT 0909111222 để tự động gộp với hội thoại 1
            [
                'channel'           => $zalo,
                'last_seen_minutes' => 8,
                'contact'           => [
                    'external_user_id' => 'sample_zalo_minh_anh_02',
                    'display_name'     => 'Minh Anh - Zalo',
                    'phone'            => '0909.111.222',
                    'address'          => '45 Lê Văn Sỹ, Q.3, TP.HCM',
                ],
                'conversation'      => [
                    'status'                => ConversationStatus::Open->value,
                    'ai_mode'               => ConversationAiMode::AiAuto->value,
                    'unread_count'          => 1,
                    'needs_human_attention' => false,
                    'outcome'               => 'pending',
                ],
                'messages'          => [
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 25, 'content' => 'Shop ơi bên Zalo này chị gửi kích thước hộp nắp gài 20x15x6cm luôn nha.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 23, 'content' => 'Dạ em đã nhận được kích thước 20x15x6cm bên Zalo rồi chị Minh Anh ơi! Bộ thiết kế đang kiểm file để đồng bộ màu với túi giấy FB luôn ạ.'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 8,  'content' => 'Ok em, có gì gửi maket qua Zalo này cho tiện chị duyệt nhé.'],
                ],
            ],

            // 3. Hội thoại Zalo OA chế độ AI Draft (có bản nháp AI chờ duyệt để test smooth transition)
            [
                'channel'           => $zalo,
                'last_seen_minutes' => 12,
                'contact'           => [
                    'external_user_id' => 'sample_zalo_quoc_bao_03',
                    'display_name'     => 'Anh Quốc Bảo (Trà Đạo)',
                    'phone'            => '0918 456 789',
                    'address'          => '128 Nguyễn Thị Minh Khai, Q.3, TP.HCM',
                    'notes'            => 'Quan tâm hộp cứng âm dương đựng set quà trà.',
                ],
                'conversation'      => [
                    'status'                => ConversationStatus::Open->value,
                    'ai_mode'               => ConversationAiMode::AiDraft->value,
                    'unread_count'          => 1,
                    'needs_human_attention' => false,
                    'outcome'               => 'pending',
                    'pending_ai_draft_text' => 'Dạ chào anh Quốc Bảo! Với 500 hộp giấy Ivory 350gsm cán màng mờ kích thước 22x16x8cm, giá trọn gói đang là 14.500đ/hộp (đã gồm bế khuôn và in 4 màu). Anh có muốn em gửi thêm mẫu khay định hình bên trong để mình chọn không ạ?',
                    'context_json'          => [
                        'smart_replies' => [
                            'Dạ bên em có mẫu thực tế tại showroom Q.3, mời anh ghé xem chất giấy ạ.',
                            'Nếu anh đặt kèm túi giấy đồng bộ sẽ được giảm thêm 5% tổng đơn hàng.',
                        ],
                    ],
                ],
                'messages'          => [
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 40, 'content' => 'Chào bên bạn, mình cần in hộp giấy đựng hộp trà 500 cái.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::Staff->value,    'minutes_ago' => 32, 'content' => 'Dạ chào anh Bảo! Anh cho em xin kích thước hộp trà (Dài x Rộng x Cao) để bên em tính định lượng giấy và báo giá chuẩn cho mình nhé.'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 12, 'content' => 'Kích thước khoảng 22x16x8cm, dùng giấy Ivory cán màng mờ cho sạch đẹp.'],
                ],
            ],

            // 4. Hội thoại Facebook cần nhân viên xử lý gấp (Escalation)
            [
                'channel'           => $fb,
                'last_seen_minutes' => 18,
                'contact'           => [
                    'external_user_id' => 'sample_fb_thu_thao_04',
                    'display_name'     => 'Lê Thu Thảo',
                    'phone'            => '0932 888 999',
                    'address'          => 'Tòa nhà Bitexco, Q.1, TP.HCM',
                    'notes'            => 'Đơn doanh nghiệp số lượng lớn, yêu cầu xuất VAT và hợp đồng.',
                ],
                'conversation'      => [
                    'status'                => ConversationStatus::Open->value,
                    'ai_mode'               => ConversationAiMode::HumanTakeover->value,
                    'unread_count'          => 1,
                    'needs_human_attention' => true,
                    'escalation_reason'     => 'Khách yêu cầu báo giá đơn sỉ 5.000 túi ép kim & xuất hóa đơn VAT',
                    'outcome'               => 'escalated',
                ],
                'messages'          => [
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 30, 'content' => 'Bên mình cần đặt 5.000 túi giấy sự kiện có ép kim logo và xuất hóa đơn VAT công ty, gấp trong 6 ngày.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 28, 'content' => 'Dạ đơn số lượng lớn 5.000 túi kèm tiến độ gấp em xin phép chuyển ngay cho quản lý kinh doanh tính giá chiết khấu sỉ và xác nhận lịch máy in cho chị trong vài phút ạ!'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 18, 'content' => 'Ok bạn báo giá sớm qua đây hoặc gọi 0932888999 giúp mình nha.'],
                ],
            ],

            // 5. Hội thoại đã chốt đơn thành công (Won)
            [
                'channel'           => $fb,
                'last_seen_minutes' => 140,
                'contact'           => [
                    'external_user_id' => 'sample_fb_hoang_nam_05',
                    'display_name'     => 'Hoàng Nam Coffee',
                    'phone'            => '0977 234 567',
                    'address'          => '88 Phan Xích Long, Phú Nhuận, TP.HCM',
                ],
                'conversation'      => [
                    'status'                => ConversationStatus::Resolved->value,
                    'ai_mode'               => ConversationAiMode::AiAuto->value,
                    'unread_count'          => 0,
                    'needs_human_attention' => false,
                    'outcome'               => 'won',
                ],
                'messages'          => [
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 300, 'content' => 'Shop báo giá 2.000 ly giấy 2 lớp in logo quán cà phê giúp mình.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 295, 'content' => 'Dạ ly giấy 2 lớp 12oz (360ml) in 2 màu số lượng 2.000 ly giá 1.350đ/ly kèm nắp bật đen ạ.'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 150, 'content' => 'Chốt 2.000 ly nhé, giao về 88 Phan Xích Long Phú Nhuận, SĐT 0977 234 567.'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::Staff->value,    'minutes_ago' => 140, 'content' => 'Dạ em đã lên đơn và chuyển xưởng sản xuất cho Hoàng Nam Coffee rồi ạ. Cảm ơn anh Nam nhiều!'],
                ],
            ],

            // 6. Khách lạ trên Facebook chưa có SĐT (test AI bóc SĐT/địa chỉ & không gộp nhầm khi phone = null)
            [
                'channel'           => $fb,
                'last_seen_minutes' => 35,
                'contact'           => [
                    'external_user_id' => 'sample_fb_ngoc_han_06',
                    'display_name'     => 'Ngọc Hân (Khách mới)',
                    'phone'            => null,
                    'address'          => null,
                ],
                'conversation'      => [
                    'status'                => ConversationStatus::Open->value,
                    'ai_mode'               => ConversationAiMode::AiDraft->value,
                    'unread_count'          => 1,
                    'needs_human_attention' => false,
                    'outcome'               => 'pending',
                ],
                'messages'          => [
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 50, 'content' => 'Shop ơi bên mình có nhận in sticker logo tiệm bánh kích thước 5cm không ạ?'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::Staff->value,    'minutes_ago' => 42, 'content' => 'Dạ có ạ! Bên em in decal chống nước cắt bế sẵn theo hình tròn/vuông đều được. Chị dự kiến in tầm bao nhiêu tem để em báo giá nha?'],
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 35, 'content' => 'Mình in trước 500 tem dùng thử nhé. Số mình 0912 345 678, giao về 210 Hai Bà Trưng, Q.1 ạ.'],
                ],
            ],

            // 7. Khách lạ trên Zalo chưa có SĐT (test tách riêng hoàn toàn với khách #6 khi chưa có SĐT & test phân trang > 5)
            [
                'channel'           => $zalo,
                'last_seen_minutes' => 65,
                'contact'           => [
                    'external_user_id' => 'sample_zalo_tuan_kiet_07',
                    'display_name'     => 'Anh Tuấn Kiệt',
                    'phone'            => null,
                    'address'          => null,
                ],
                'conversation'      => [
                    'status'                => ConversationStatus::Pending->value,
                    'ai_mode'               => ConversationAiMode::AiAuto->value,
                    'unread_count'          => 0,
                    'needs_human_attention' => false,
                    'outcome'               => 'pending',
                ],
                'messages'          => [
                    ['direction' => 'inbound',  'sender_type' => MessageSenderType::Customer->value, 'minutes_ago' => 75, 'content' => 'Bên em có làm menu nhựa PVC chống nước cho quán nhậu không?'],
                    ['direction' => 'outbound', 'sender_type' => MessageSenderType::AiAuto->value,   'minutes_ago' => 65, 'content' => 'Dạ có anh Tuấn Kiệt ơi! Menu PVC 4 lớp bo góc dày dặn chống nước tuyệt đối, in từ 10 cuốn trở lên. Anh cần làm khổ A4 hay A3 ạ?'],
                ],
            ],
        ];
    }
}
