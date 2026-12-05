@extends('web.nexus.page')
@section('title', 'Product editor')
@section('page', 'vendor-product-form')
@section('content')
<div id="nx-app" data-page="vendor-product-form" @isset($productId) data-product-id="{{ $productId }}" @endisset>
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
