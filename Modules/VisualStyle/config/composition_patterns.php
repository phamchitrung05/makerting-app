<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh mục 17 cấu trúc sắp xếp đối tượng bên trong khung.
 * CÁC HÀM/METHOD TRONG FILE: Không có.
 * INPUT: Mã bố cục C01–C17 dùng chung cho DNA và prompt tạo ảnh.
 * OUTPUT: Nhãn Việt, điều kiện chọn, chỉ dẫn tiếng Anh và cách thích ứng.
 * SIDE EFFECT: Không; không quy định dáng vỏ hay đường bế.
 * =====================================================================
 */
return [
    'C01' => [
        'label' => 'C01 · Trung tâm',
        'when_to_use' => 'Có một chủ thể hoặc tiêu đề chính ở tâm và các thành phần phụ cân bằng xung quanh.',
        'prompt_directive' => 'centered focal composition with primary subject/title anchored at visual center and supporting elements balanced around it',
        'adaptation' => 'Giữ điểm nhấn ở tâm, giảm kích thước nhóm phụ và xuống dòng tiêu đề trong vùng giữa khi chữ dài.',
    ],
    'C02' => [
        'label' => 'C02 · Chia hai vùng',
        'when_to_use' => 'Có vùng hình và vùng chữ riêng, chia trái–phải hoặc trên–dưới rõ ràng.',
        'prompt_directive' => 'two-zone split layout separating artwork zone and text zone cleanly (left-right or top-bottom)',
        'adaptation' => 'Tăng phần diện tích cho vùng chữ dài hoặc chuyển từ chia trái–phải sang trên–dưới khi khung hẹp.',
    ],
    'C03' => [
        'label' => 'C03 · Xếp tầng',
        'when_to_use' => 'Các nhóm hình và chữ nối tiếp thành tầng với thứ tự đọc từ trên xuống.',
        'prompt_directive' => 'vertical stacked tiers arranged in clear top-to-bottom reading sequence',
        'adaptation' => 'Điều chỉnh chiều cao từng tầng theo lượng chữ, giảm khoảng cách phụ nhưng giữ thứ tự đọc.',
    ],
    'C04' => [
        'label' => 'C04 · Đường chéo',
        'when_to_use' => 'Có hai điểm nhấn chính liên kết theo trục chéo tạo hướng chuyển động.',
        'prompt_directive' => 'dynamic diagonal axis linking two main focal anchors while keeping small text horizontal and legible',
        'adaptation' => 'Giảm độ nghiêng và khoảng cách hai điểm nhấn khi chật; giữ chữ nhỏ nằm ngang, xuống dòng chữ dài.',
    ],
    'C05' => [
        'label' => 'C05 · Tỏa tâm',
        'when_to_use' => 'Các thành phần thực sự tỏa tia từ cùng một tâm; đường bế tròn riêng lẻ không đủ bằng chứng.',
        'prompt_directive' => 'radial composition radiating outward from a shared center while keeping text horizontal/readable',
        'adaptation' => 'Rút ngắn tia và giãn góc giữa các nhóm; đưa chữ dài về khối ngang dễ đọc gần tâm.',
    ],
    'C06' => [
        'label' => 'C06 · Theo trục lệch',
        'when_to_use' => 'Có trục dọc lệch tâm nối thương hiệu một phía với tiêu đề và chi tiết phía đối diện.',
        'prompt_directive' => 'off-center vertical axis aligning brand/logo on one side and main title/details along the opposite side of the axis',
        'adaptation' => 'Dịch trục để dành thêm bề rộng cho nhóm chữ dài, giữ các khối bám trục và khoảng cách nhất quán.',
    ],
    'C07' => [
        'label' => 'C07 · Tam giác',
        'when_to_use' => 'Có đúng ba nhóm neo chính: một điểm nhấn ở đỉnh và hai nhóm phụ cân bằng ở đáy.',
        'prompt_directive' => 'triangular three-anchor hierarchy with main focal point at apex and two supporting groups balanced at base corners',
        'adaptation' => 'Co chiều cao tam giác hoặc mở rộng đáy cho chữ dài, giữ điểm nhấn ở đỉnh và không tạo thêm nội dung.',
    ],
    'C08' => [
        'label' => 'C08 · Theo vòng cung đơn',
        'when_to_use' => 'Một tiêu đề ngắn chạy trên một cung ôm hình trung tâm; không suy từ đường bế tròn.',
        'prompt_directive' => 'single curved baseline arc where one short headline hugs the contour of the central illustration',
        'adaptation' => 'Mở bán kính cung khi chữ dài; chuyển phần chữ phụ xuống hàng ngang, không ép thêm vòng chữ.',
    ],
    'C09' => [
        'label' => 'C09 · Đồng tâm nhiều vòng',
        'when_to_use' => 'Có nhiều dải thông tin trên các bán kính đồng tâm quanh biểu tượng, không chỉ một cung chữ.',
        'prompt_directive' => 'concentric multi-ring structure around a central emblem, each information band occupying a distinct radius',
        'adaptation' => 'Nới bán kính dải chữ dài và giảm nhóm phụ, giữ khoảng cách giữa các vòng để tránh chồng chữ.',
    ],
    'C10' => [
        'label' => 'C10 · Lưới mô-đun',
        'when_to_use' => 'Nhiều mục ngang vai lặp lại cùng vị trí tương đối cho hình, tên và thông tin.',
        'prompt_directive' => 'repeating modular grid cells with consistent relative positions for item visual, name, and info',
        'adaptation' => 'Giảm số cột và tăng chiều cao hàng khi chữ dài; giữ cùng cấu trúc bên trong mọi ô.',
    ],
    'C11' => [
        'label' => 'C11 · Lưới phân cấp',
        'when_to_use' => 'Có mục chủ đạo chiếm nhiều ô và các mục phụ nằm trong các ô nhỏ hơn.',
        'prompt_directive' => 'asymmetric hierarchical grid where hero item spans multiple cells and secondary items align in smaller cells',
        'adaptation' => 'Cho nhóm chữ dài chiếm thêm ô hoặc chuyển nhóm phụ xuống hàng sau, giữ ưu thế diện tích của mục chính.',
    ],
    'C12' => [
        'label' => 'C12 · Chữ L',
        'when_to_use' => 'Chữ bám một cạnh dọc và dải đáy, để vùng trong mở cho hình chính.',
        'prompt_directive' => 'L-shaped text framing along one vertical edge and bottom bar, leaving an open inner area for hero artwork',
        'adaptation' => 'Nới dải đáy hoặc xuống dòng dọc cạnh khi chữ dài, giữ vùng hình chính thông thoáng.',
    ],
    'C13' => [
        'label' => 'C13 · Ôm chữ U',
        'when_to_use' => 'Họa tiết ôm trái, đáy và phải, để trống vùng trên giữa cho tiêu đề.',
        'prompt_directive' => 'U-shaped botanical/motif cradle wrapping left, bottom, and right edges while leaving top-center open for title',
        'adaptation' => 'Hạ thấp hoặc thu mảnh hai nhánh họa tiết khi tiêu đề dài, giữ phần mở trên giữa.',
    ],
    'C14' => [
        'label' => 'C14 · Đường cong S',
        'when_to_use' => 'Ít nhất ba điểm neo so le được nối bằng hướng nhìn uốn cong hình chữ S.',
        'prompt_directive' => 'gentle S-curve visual flow guiding the eye smoothly across three or more staggered anchors',
        'adaptation' => 'Giảm biên độ đường cong khi khung hẹp và nới khoảng cách điểm neo chứa chữ dài.',
    ],
    'C15' => [
        'label' => 'C15 · So le',
        'when_to_use' => 'Nhiều hàng luân phiên đổi phía hình và chữ, có ranh giới hàng rõ ràng.',
        'prompt_directive' => 'alternating zigzag rows swapping visual and text sides row by row with clear row separation',
        'adaptation' => 'Tăng chiều cao hàng có chữ dài và thu hình phụ, giữ nhịp đổi bên và khoảng cách giữa các hàng.',
    ],
    'C16' => [
        'label' => 'C16 · Chồng lớp',
        'when_to_use' => 'Nền, chữ chính và điểm nhấn tiền cảnh giao nhẹ tạo chiều sâu thống nhất.',
        'prompt_directive' => 'cohesive layered depth integrating background, bold main typography, and subtle overlapping foreground accents without obscuring text diacritics',
        'adaptation' => 'Giảm mức chồng lấn khi nhiều chữ; giữ vùng sạch quanh dấu tiếng Việt và thu chi tiết tiền cảnh.',
    ],
    'C17' => [
        'label' => 'C17 · Cụm tự do',
        'when_to_use' => 'Nhóm tiêu đề và chủ thể làm neo, các cụm vệ tinh nhỏ sắp tự do với khoảng thở rộng.',
        'prompt_directive' => 'playful freeform clusters anchored around main title+subject group with smaller satellite clusters and generous breathing room',
        'adaptation' => 'Gom các cụm phụ gần nhau và dành vùng lớn hơn cho tiêu đề dài, giữ thứ bậc và khoảng thở.',
    ],
];
