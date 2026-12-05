@extends('web.nexus.page')
@section('title', 'Request a return')
@section('page', 'return-new')
@section('content')
<div id="nx-app" data-page="return-new" data-order-number="{{ $orderNumber }}">
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
