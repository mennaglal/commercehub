@extends('web.nexus.page')
@section('title', 'Order confirmation')
@section('page', 'order-success')
@section('content')
<div id="nx-app" data-page="order-success" data-order-number="{{ $orderNumber }}">
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
