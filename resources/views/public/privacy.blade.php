{{--
  =====================================================================
  CHỨC NĂNG FILE: Trang public "Chính sách quyền riêng tư" (/privacy-policy),
  gồm bản tiếng Việt và bản tiếng Anh cho bên duyệt ứng dụng (Pinterest...).
  =====================================================================
  - INPUT: thông tin liên hệ công khai từ `GeneralSettings::safePublicContact()`.
  - Nội dung phải khớp cách hệ thống thật sự lưu dữ liệu. Đổi cách lưu Pin,
    thêm kênh chat hoặc thêm bên xử lý dữ liệu thì sửa cả 2 bản và ngày cập nhật.
  - Không đặt liên kết sang khu vực quản trị.
  =====================================================================
--}}
@extends('public.layout')

@section('title', 'Chính sách quyền riêng tư — Malibu Print')
@section('meta_description', 'Malibu Print thu thập, sử dụng, bảo vệ và xóa dữ liệu cá nhân như thế nào, gồm cả dữ liệu từ tài khoản Pinterest đã kết nối.')

@php
  $contact = \Modules\Settings\Settings\GeneralSettings::safePublicContact();
@endphp

@push('styles')
<style>
  .policy {
    max-width: 760px;
    margin: 0 auto;
    padding: 40px 20px 64px;
    overflow-wrap: anywhere;
  }
  .policy a { color: #1d4ed8; }
  .policy nav { display: flex; flex-wrap: wrap; gap: 8px 20px; margin-bottom: 32px; }
  .policy h1 { margin: 0 0 8px; color: #0f172a; font-size: 1.875rem; line-height: 1.25; }
  .policy h2 { margin: 32px 0 8px; color: #0f172a; font-size: 1.25rem; line-height: 1.35; }
  .policy p { margin: 0 0 12px; }
  .policy ul { margin: 0 0 12px; padding-inline-start: 22px; }
  .policy li { margin-bottom: 6px; }
  .policy-date { color: #64748b; }
  .policy article + article { margin-top: 56px; padding-top: 40px; border-top: 1px solid #e5e7eb; }
</style>
@endpush

@section('content')
  <main class="policy">
    <nav aria-label="Điều hướng trang">
      <a href="{{ route('public.home') }}">Trang chủ</a>
      <a href="#vi">Tiếng Việt</a>
      <a href="#en" lang="en">English</a>
    </nav>

    <article id="vi">
      <h1>Chính sách quyền riêng tư</h1>
      <p class="policy-date">Cập nhật lần cuối: 30/12/2026</p>
      <p>
        Malibu Print là xưởng thiết kế và in ấn bao bì, tem nhãn. Trang này nói rõ chúng tôi thu thập dữ liệu gì,
        dùng vào việc gì và bạn có thể yêu cầu xem, sửa hoặc xóa dữ liệu ra sao. Chính sách áp dụng cho website này
        và phần mềm quản lý nội bộ mà nhân viên Malibu Print sử dụng.
      </p>

      <h2>1. Dữ liệu chúng tôi thu thập</h2>
      <ul>
        <li><strong>Thông tin liên hệ và đơn hàng:</strong> tên, thương hiệu, số điện thoại, địa chỉ, sản phẩm đã đặt, tình trạng giao hàng và thanh toán.</li>
        <li><strong>Tin nhắn:</strong> khi bạn nhắn cho Malibu Print qua Facebook Messenger hoặc Zalo, chúng tôi nhận nội dung, tệp đính kèm, tên hiển thị, ảnh đại diện và mã người dùng do nền tảng đó cung cấp.</li>
        <li><strong>Tệp thiết kế:</strong> logo, hình ảnh và nội dung in bạn gửi.</li>
        <li><strong>Dữ liệu kỹ thuật:</strong> địa chỉ IP, loại trình duyệt và cookie cần thiết để website hoạt động.</li>
      </ul>

      <h2>2. Mục đích sử dụng</h2>
      <ul>
        <li>Tư vấn, báo giá, thiết kế, in và giao hàng.</li>
        <li>Trả lời tin nhắn, chăm sóc sau bán hàng và xử lý khiếu nại.</li>
        <li>Đối soát thanh toán, công nợ và bảo đảm an toàn hệ thống.</li>
      </ul>
      <p>Chúng tôi không bán dữ liệu cá nhân.</p>

      <h2>3. Dữ liệu từ Pinterest</h2>
      <p>
        Phần mềm nội bộ có thể kết nối với tài khoản Pinterest khi chủ tài khoản đồng ý trên trang ủy quyền của Pinterest.
        Phần mềm chỉ xin quyền đọc, không đăng, sửa hoặc xóa nội dung trên Pinterest.
      </p>
      <ul>
        <li><strong>Dữ liệu được đọc:</strong> tên và ảnh đại diện tài khoản, danh sách bảng (gồm cả bảng bí mật nếu tùy chọn này được bật), các Pin trong bảng.</li>
        <li><strong>Dữ liệu được lưu:</strong> thông tin tài khoản và bảng; mã truy cập ở dạng mã hóa; ảnh, tiêu đề và liên kết gốc của những Pin được nhân viên chọn lưu hoặc nằm trong bảng được chọn đồng bộ.</li>
        <li><strong>Mục đích:</strong> làm tư liệu tham khảo nội bộ về màu sắc, bố cục và phong cách. Công cụ AI có thể được dùng để phân tích các đặc điểm này. Chúng tôi không dùng dữ liệu Pinterest để huấn luyện mô hình AI, nhắm quảng cáo hoặc bán lại.</li>
        <li><strong>Ngắt kết nối:</strong> mã truy cập bị xóa khỏi hệ thống ngay khi chủ tài khoản ngắt kết nối trong phần mềm. Chủ tài khoản cũng có thể thu hồi quyền trong phần cài đặt của Pinterest. Pin đã lưu trước đó được xóa khi có yêu cầu gửi tới địa chỉ liên hệ bên dưới.</li>
      </ul>
      <p>Malibu Print không phải là đơn vị trực thuộc hay được Pinterest bảo trợ.</p>

      <h2>4. Bên nhận dữ liệu</h2>
      <p>Chúng tôi chỉ chia sẻ phần dữ liệu cần cho từng công việc với:</p>
      <ul>
        <li>Đơn vị vận chuyển, để giao hàng cho bạn.</li>
        <li>Nền tảng nhắn tin bạn đang dùng, để gửi câu trả lời.</li>
        <li>Nhà cung cấp máy chủ, lưu trữ và dịch vụ AI hỗ trợ soạn trả lời, phân tích hình ảnh và thiết kế. Một số nhà cung cấp có thể xử lý dữ liệu ở ngoài Việt Nam.</li>
        <li>Cơ quan nhà nước có thẩm quyền, khi pháp luật yêu cầu.</li>
      </ul>

      <h2>5. Lưu giữ và bảo mật</h2>
      <p>
        Dữ liệu được giữ trong thời gian cần để phục vụ đơn hàng, đặt in lại, đối soát và thực hiện nghĩa vụ theo pháp luật.
        Kết nối tới website được mã hóa bằng HTTPS, mã truy cập của bên thứ ba được mã hóa khi lưu, và nhân viên chỉ
        xem được dữ liệu theo quyền được cấp. Không hệ thống nào an toàn tuyệt đối, nhưng chúng tôi sẽ xử lý và thông báo
        sự cố theo quy định của pháp luật.
      </p>

      <h2>6. Quyền của bạn</h2>
      <p>
        Bạn có thể yêu cầu xem, sửa, xóa dữ liệu của mình hoặc rút lại sự đồng ý bằng cách liên hệ với chúng tôi.
        Chúng tôi có thể cần xác minh bạn là chủ dữ liệu. Một số thông tin đơn hàng và thanh toán có thể phải được giữ lại
        theo pháp luật.
      </p>

      <h2>7. Thay đổi chính sách</h2>
      <p>Khi chính sách thay đổi, chúng tôi cập nhật nội dung và ngày ở đầu trang này.</p>

      <h2>8. Liên hệ</h2>
      <p>{{ $contact['name'] }}</p>
      @if ($contact['email'] . $contact['phone'] . $contact['address'] !== '')
        <ul>
          @if ($contact['email'] !== '')
            <li>Email: <a href="mailto:{{ $contact['email'] }}">{{ $contact['email'] }}</a></li>
          @endif
          @if ($contact['phone'] !== '')
            <li>Điện thoại: <a href="tel:{{ $contact['phone'] }}">{{ $contact['phone'] }}</a></li>
          @endif
          @if ($contact['address'] !== '')
            <li>Địa chỉ: {{ $contact['address'] }}</li>
          @endif
        </ul>
      @else
        <p>Hãy nhắn cho Malibu Print qua Facebook Messenger hoặc Zalo.</p>
      @endif
    </article>

    <article id="en" lang="en">
      <h1>Privacy Policy</h1>
      <p class="policy-date">Last updated: December 30, 2026</p>
      <p>
        Malibu Print is a packaging and label design and printing workshop in Vietnam. This page explains what data we
        collect, how we use it, and how you can ask to see, correct or delete it. It covers this website and the internal
        management software used by Malibu Print staff.
      </p>

      <h2>1. Data we collect</h2>
      <ul>
        <li><strong>Contact and order details:</strong> name, brand, phone number, address, products ordered, delivery and payment status.</li>
        <li><strong>Messages:</strong> when you message Malibu Print on Facebook Messenger or Zalo, we receive the content, attachments, display name, profile picture and user ID provided by that platform.</li>
        <li><strong>Design files:</strong> logos, images and print content you send us.</li>
        <li><strong>Technical data:</strong> IP address, browser type and the cookies needed to run the website.</li>
      </ul>

      <h2>2. How we use it</h2>
      <ul>
        <li>To advise, quote, design, print and deliver.</li>
        <li>To answer messages, provide after-sales support and handle complaints.</li>
        <li>To reconcile payments and keep our systems secure.</li>
      </ul>
      <p>We do not sell personal data.</p>

      <h2>3. Pinterest data</h2>
      <p>
        Our internal software can connect to a Pinterest account once the account owner gives permission on Pinterest's
        authorization page. It requests read-only access and does not publish, edit or delete anything on Pinterest.
      </p>
      <ul>
        <li><strong>Data we read:</strong> account name and profile picture, the list of boards (including secret boards if that option is turned on), and the Pins on those boards.</li>
        <li><strong>Data we store:</strong> account and board details; access tokens in encrypted form; and the image, title and source link of Pins that staff choose to save or that belong to a board selected for syncing.</li>
        <li><strong>Purpose:</strong> internal reference for color, layout and style. AI tools may be used to analyze these traits. We do not use Pinterest data to train AI models, target advertising or resell.</li>
        <li><strong>Disconnecting:</strong> access tokens are deleted from our system as soon as the account owner disconnects in the software. The owner can also revoke access in their Pinterest settings. Previously saved Pins are deleted on request, using the contact details below.</li>
      </ul>
      <p>Malibu Print is not affiliated with or endorsed by Pinterest.</p>

      <h2>4. Who receives data</h2>
      <p>We share only the data needed for each task with:</p>
      <ul>
        <li>Delivery companies, to deliver your order.</li>
        <li>The messaging platform you use, to send our replies.</li>
        <li>Hosting, storage and AI service providers that help us draft replies, analyze images and create designs. Some of them may process data outside Vietnam.</li>
        <li>Government authorities, when the law requires it.</li>
      </ul>

      <h2>5. Retention and security</h2>
      <p>
        We keep data for as long as needed to serve orders, reprints, reconciliation and legal obligations. Connections to
        this website are encrypted with HTTPS, third-party access tokens are encrypted at rest, and staff can only see data
        according to the permissions they are given. No system is completely secure, but we will handle and report incidents
        as the law requires.
      </p>

      <h2>6. Your rights</h2>
      <p>
        You can ask to see, correct or delete your data, or withdraw consent, by contacting us. We may need to verify that
        the data is yours. Some order and payment records may have to be kept by law.
      </p>

      <h2>7. Changes</h2>
      <p>When this policy changes, we update the text and the date at the top of this page.</p>

      <h2>8. Contact</h2>
      <p>{{ $contact['name'] }}</p>
      @if ($contact['email'] . $contact['phone'] . $contact['address'] !== '')
        <ul>
          @if ($contact['email'] !== '')
            <li>Email: <a href="mailto:{{ $contact['email'] }}">{{ $contact['email'] }}</a></li>
          @endif
          @if ($contact['phone'] !== '')
            <li>Phone: <a href="tel:{{ $contact['phone'] }}">{{ $contact['phone'] }}</a></li>
          @endif
          @if ($contact['address'] !== '')
            <li>Address: {{ $contact['address'] }}</li>
          @endif
        </ul>
      @else
        <p>Please message Malibu Print on Facebook Messenger or Zalo.</p>
      @endif
    </article>
  </main>
@endsection
