/* eslint-disable camelcase */
/*
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp cấu trúc file `.txt` mẫu theo từng loại nội
 * dung để AI Chrome / CTV kết xuất dữ liệu chuẩn cho Writing Profile.
 * =====================================================================
 *
 * Hiện tại triển khai mẫu chuyên biệt cho:
 * - `sales_consultation`: Văn phong tư vấn bán hàng (Zalo / Messenger).
 *
 * CÁC HÀM TRONG FILE:
 * - getWritingSampleTemplate(contentType): trả `{ filename, label, content }`
 *   hoặc `null` nếu loại nội dung chưa có mẫu.
 * =====================================================================
 */

export const WRITING_SAMPLE_TEMPLATES = {
  sales_consultation: {
    filename: 'mau-tu-van-ban-hang.txt',
    label: 'Văn phong tư vấn bán hàng',
    content: [
      '================================================================================',
      'HƯỚNG DẪN DÀNH CHO AI TRÊN CHROME — KẾT XUẤT FILE .TXT VĂN PHONG TƯ VẤN BÁN HÀNG',
      '================================================================================',
      'Mục tiêu: Đọc lịch sử chat Zalo/Messenger của nhân viên tư vấn (Sale), chọn lọc',
      'và tổng hợp thành 1 tệp .txt văn bản thuần đầy đủ bằng chứng để Agent',
      'Writing Profile giải mã chính xác cả 7 trục DNA Văn phong tư vấn bán hàng.',
      '',
      '--------------------------------------------------------------------------------',
      'PHẦN 1. CHECKLIST 7 TRỤC DNA BẮT BUỘC PHẢI CÓ BẰNG CHỨNG TRONG FILE KẾT XUẤT',
      '--------------------------------------------------------------------------------',
      'Khi lọc tin nhắn từ lịch sử chat Zalo, AI Chrome cần thu thập đủ các dạng câu',
      'trả lời thật của Sale sao cho phản ánh rõ 7 nhóm tiêu chí sau:',
      '',
      '1. VAI VẾ & XƯNG HÔ (persona_stance):',
      '   - Vai vế tư vấn viên (chủ shop gần gũi / chuyên viên kỹ thuật / bạn đồng hành).',
      '   - Khoảng cách giao tiếp (rất gần gũi, thân thiện hay chuyên nghiệp chuẩn mực).',
      '   - Đại từ tự xưng nguyên văn của Sale (vd: "em", "bên em", "shop", "mình").',
      '   - Cách gọi khách hàng nguyên văn (vd: "anh/chị", "chị", "bạn").',
      '   - Cách thể hiện tâm thế hỗ trợ & mức chia sẻ trải nghiệm thực tế.',
      '',
      '2. SẮC THÁI GIỌNG ĐIỆU & CẢM XÚC (tone_emotion):',
      '   - Mức độ đời thường ↔ trang trọng; đồng cảm cảm xúc ↔ lý tính dữ kiện.',
      '   - Mức độ nghiêm túc ↔ dí dỏm; mềm mỏng gợi mở ↔ quyết đoán.',
      '   - Thái độ chủ đạo xuyên suốt và các điểm chạm cảm xúc hay dùng.',
      '',
      '3. NHỊP CHAT & ĐỘ GỌN TIN NHẮN (syntax_cadence):',
      '   - Độ dài thực tế mỗi lượt nhắn (thường 2–4 câu súc tích hoặc tách ý gọn).',
      '   - Tỷ lệ câu đơn gọn so với câu ghép; nhịp xuống dòng trên điện thoại.',
      '   - Thói quen cú pháp đặc trưng (tỉnh lược chủ ngữ, chốt câu ngắn 3–5 từ...).',
      '',
      '4. NGÔN TỪ CHĂM SÓC KHÁCH & KÍNH NGỮ (lexicon_mechanics):',
      '   - Tầng từ vựng (khẩu ngữ đời sống / phổ thông sáng rõ / bán trang trọng / chuyên môn).',
      '   - Mức xen từ tiếng Anh quen thuộc (vd: size, combo, freeship, feedback...).',
      '   - Kính ngữ & trợ từ thiện cảm nguyên văn (vd: "dạ", "vâng", "ạ", "nhé", "nha", "luôn").',
      '   - Cụm cửa miệng, từ chuyển ý quen dùng, mật độ emoji và dấu câu (!, ?, ..., —).',
      '',
      '5. KỸ THUẬT TƯ VẤN & ĐIỀU HƯỚNG CHỐT ĐƠN (sales_consultation_flow):',
      '   - Cách mở lời chào & xác nhận nhu cầu khách vừa hỏi.',
      '   - Kỹ thuật hỏi khai thác nhu cầu (hỏi 1 câu ngắn, gợi 2–3 lựa chọn, hay trả lời trước rồi hỏi).',
      '   - Cách trình bày giá trị sản phẩm/giải pháp (gắn lợi ích theo nhu cầu, gạch đầu dòng, neo giá trị).',
      '   - Cách điều hướng bước tiếp theo / chốt đơn (chốt mềm, xin SĐT/địa chỉ, hẹn gửi ảnh thật).',
      '',
      '6. XỬ LÝ TỪ CHỐI & TẠO NIỀM TIN (objection_and_trust):',
      '   - Mẫu câu Sale đáp lại khi khách chê đắt, chần chừ cần suy nghĩ hoặc so sánh nơi khác.',
      '   - Yếu tố tạo uy tín hay nhắc (bảo hành, đổi trả, ảnh thật/video cận, feedback, chất liệu/thông số).',
      '   - Chuẩn mực trung thực & giữ thiện cảm khi tư vấn.',
      '',
      '7. RANH GIỚI & CÂU NEO GIỌNG (guardrails_anchors):',
      '   - Giữ nguyên vài tên sản phẩm / mức giá / chính sách có trong tin nhắn thật để Agent',
      '     Writing Profile nhận diện và tách vào danh sách cách ly (không rò sang sản phẩm khác).',
      '   - Giữ các câu mở lời, chuyển ý, xử lý từ chối và chốt đơn hay nhất làm câu neo giọng.',
      '',
      '--------------------------------------------------------------------------------',
      'PHẦN 2. QUY TẮC ĐỊNH DẠNG FILE ĐẦU RA (ĐỂ UPLOAD LÊN WRITING PROFILE KHÔNG BỊ NHIỄU)',
      '--------------------------------------------------------------------------------',
      '1. CHỈ XUẤT VĂN BẢN THUẦN LỜI CỦA SALE:',
      '   - Tuyệt đối BỎ toàn bộ tin nhắn của Khách hàng.',
      '   - KHÔNG chép lại tiêu đề mục ("[1. VAI VẾ]", "Tình huống 1:"), KHÔNG ghi "Khách:" / "Sale:".',
      '   - KHÔNG ghi ngày giờ, tên tài khoản, không chèn lời giải thích hay nhận xét của AI Chrome.',
      '   - KHÔNG giữ lại phần hướng dẫn này trong file kết xuất cuối cùng.',
      '2. GIỮ NGUYÊN VĂN TỪNG CHỮ & DẤU CÂU:',
      '   - Không tự viết lại cho văn hoa; giữ nguyên chính tả, cách viết tắt, kính ngữ, emoji thật.',
      '   - Ngăn cách mỗi lượt tin nhắn / tình huống tư vấn bằng đúng 1 dòng trống.',
      '3. ĐỘ DÀI & MÃ HÓA:',
      '   - Lưu tệp .txt chuẩn UTF-8. Độ dài khuyên dùng: 250 – 1.500 từ (tối thiểu 80 từ, tối đa 30.000 ký tự).',
      '   - Có thể xuất 2 – 5 tệp .txt (mỗi tệp 1 nhóm cuộc hội thoại tiêu biểu) để Agent đối chiếu chéo.',
      '================================================================================',
      'PHẦN 3. BẢN KẾT XUẤT MẪU CHUẨN ĐẦU RA (AI CHROME XUẤT ĐÚNG HÌNH THỨC BÊN DƯỚI)',
      '================================================================================',
      '',
      'Dạ em chào anh/chị ạ! Em nhận được tin nhắn mình đang quan tâm mẫu áo polo công sở bên em rồi nhé. Anh/chị cho em hỏi mình mua mặc đi làm hằng ngày hay làm quà tặng để em chọn đúng dòng vải hợp nhất cho mình ạ?',
      '',
      'Dạ mẫu này bên em có đủ 2 phom gọn và thoải mái luôn ạ. Nếu anh hay mặc đi làm cả ngày cần thoáng mát, không nhăn khi ngồi văn phòng thì chọn dòng vải cá sấu cotton lạnh 260gsm này là chuẩn nhất luôn đó anh:',
      '- Bề mặt dệt mịn, thấm hút mồ hôi nhanh và không bị bí lưng',
      '- Cổ áo bo dệt 2 lớp dày dặn, giặt máy thoải mái vẫn giữ nguyên form',
      '- Đủ size M đến XXL cho người từ 52kg đến 88kg',
      '',
      'Em gửi thêm hình chụp thật cận chất vải và bảng màu thực tế dưới ánh sáng tự nhiên để anh/chị dễ hình dung nhé! Bên em cam kết đúng chất liệu như mô tả, hỗ trợ đổi size tận nơi miễn phí trong 7 ngày nếu mặc chưa vừa ý ạ.',
      '',
      'Dạ em hiểu anh/chị băn khoăn mức giá 389k nhìn qua sẽ cao hơn hàng phổ thông một chút ạ. Nhưng nói thật là dòng này bên em đặt dệt riêng sợi chống xù, mặc bền suốt 1–2 năm màu vẫn tươi chứ không giãn cổ sau vài lần giặt đâu anh. Nếu mình lấy từ 2 áo trở lên bên em còn giảm thêm 40k và miễn phí vận chuyển toàn quốc luôn nhé!',
      '',
      'Còn nếu anh/chị muốn cân đối ngân sách nhẹ hơn tầm 250k bên em cũng có mẫu cotton cơ bản mặc rất êm, để em gửi ảnh sang anh/chị so sánh thử 2 mẫu xem ưng dáng nào hơn nha.',
      '',
      'Dạ nếu anh/chị chốt màu xanh than hoặc trắng bên trên, mình nhắn giúp em chiều cao cân nặng kèm SĐT và địa chỉ nhận hàng để em kiểm tra kho giữ đúng size rồi đóng gói gửi luôn trong chiều nay cho kịp lịch nhé ạ!',
      '',
    ].join('\n'),
  },
}

/**
 * CHỨC NĂNG: Lấy mẫu file `.txt` tương ứng với `contentType` nếu đã được hỗ trợ.
 * INPUT: string contentType.
 * OUTPUT: { filename: string, label: string, content: string } | null.
 */
export function getWritingSampleTemplate(contentType) {
  const key = String(contentType || '').trim()
  if (!key)
    return null

  return WRITING_SAMPLE_TEMPLATES[key] || null
}
