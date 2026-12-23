<nav class="flex gap-1 rounded-xl border bg-white p-1 text-center text-sm font-bold">
    @foreach(['dashboard'=>'index','orders'=>'orders','inventory'=>'inventory'] as $label=>$route)
        <a href="{{ route('owner.stock.'.$route, $period ?? []) }}" @class(['flex-1 rounded-lg px-2 py-3', 'bg-blue-700 text-white'=>$tab===$label, 'text-slate-600 hover:bg-slate-100'=>$tab!==$label])>{{ __('stock.'.$label) }}</a>
    @endforeach
</nav>
@if(session('status'))<p class="rounded-xl bg-emerald-50 p-3 text-sm font-semibold text-emerald-800">{{ session('status') }}</p>@endif
@if($errors->any())<p role="alert" class="rounded-xl bg-rose-50 p-3 text-sm font-semibold text-rose-800">{{ $errors->first() }}</p>@endif
<script data-cfasync="false" defer src="{{ \App\Http\Controllers\DocumentAssetController::url('stock') }}"></script>
