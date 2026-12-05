@extends('web.nexus.page')
@section('title', $store->name)
@section('page', 'store')
@section('content')
<div id="nx-app" data-page="store" data-store-id="{{ $store->id }}" data-slug="{{ $slug }}">
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
