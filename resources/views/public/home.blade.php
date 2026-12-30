@extends('public.layout')

@section('title', 'Malibu Print')
@section('meta_description', 'Malibu Print — Thiết kế & In ấn bao bì, tem nhãn chuyên nghiệp.')

@push('styles')
<style>
  .public-shell {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 32px 20px;
    text-align: center;
  }
  .public-card {
    max-width: 560px;
    width: 100%;
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    padding: 40px 32px;
    box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
  }
  .public-brand {
    font-size: 1.75rem;
    font-weight: 700;
    letter-spacing: -0.02em;
    color: #0f172a;
    margin: 0 0 12px;
  }
  .public-desc {
    margin: 0;
    color: #64748b;
    font-size: 0.975rem;
  }
  .public-link { display: inline-block; margin-top: 20px; color: #1d4ed8; }
</style>
@endpush

@section('content')
  <main class="public-shell">
    <section class="public-card">
      <h1 class="public-brand">Malibu Print</h1>
      <p class="public-desc">
        Website đang được cập nhật nội dung. Vui lòng quay lại sau.
      </p>
    </section>
    <a class="public-link" href="{{ route('public.privacy') }}">Chính sách quyền riêng tư</a>
  </main>
@endsection
