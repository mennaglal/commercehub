@extends('web.nexus.page')
@section('title', 'Catalog')
@section('page', 'shop')
@section('content')
<div id="nx-app" data-page="shop" >
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
