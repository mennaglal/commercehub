@extends('web.nexus.page')
@section('title', 'Sign in')
@section('page', 'login')
@section('content')
<div id="nx-app" data-page="login" >
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
