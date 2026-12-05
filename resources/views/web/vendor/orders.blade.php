@extends('web.nexus.page')
@section('title', 'Store orders')
@section('page', 'vendor-orders')
@section('content')
<div id="nx-app" data-page="vendor-orders" >
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
