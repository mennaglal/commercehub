@extends('web.nexus.page')
@section('title', 'Vendor dashboard')
@section('page', 'vendor')
@section('content')
<div id="nx-app" data-page="vendor" >
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
