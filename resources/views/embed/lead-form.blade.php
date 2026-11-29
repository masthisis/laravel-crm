<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>درخواست تماس</title>
    <style>
        @font-face { font-family: 'Vazirmatn'; font-weight: 400 700; src: url('{{ asset('fonts/Vazirmatn-Regular.woff2') }}') format('woff2'); }
        * { box-sizing: border-box; }
        body { font-family: "Vazirmatn", Tahoma, system-ui, sans-serif; margin: 0; padding: 16px; background: #f8fafc; }
        .card { max-width: 420px; margin: 0 auto; background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 1px 3px rgba(0,0,0,.12); }
        h1 { font-size: 20px; margin: 0 0 4px; color: #0f172a; }
        p.sub { font-size: 14px; color: #64748b; margin: 0 0 16px; }
        label { display: block; font-size: 13px; font-weight: 600; color: #334155; margin: 12px 0 4px; }
        input, textarea { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; }
        input:focus, textarea:focus { outline: 2px solid #6366f1; border-color: #6366f1; }
        button { width: 100%; margin-top: 16px; padding: 12px; background: #6366f1; color: #fff; border: 0; border-radius: 8px; font-size: 15px; font-weight: 600; cursor: pointer; }
        button:hover { background: #4f46e5; }
        .success { background: #dcfce7; color: #166534; border-radius: 8px; padding: 12px; font-size: 14px; }
        .error { background: #fee2e2; color: #991b1b; border-radius: 8px; padding: 12px; font-size: 14px; }
        .hidden { display: none; }
    </style>
</head>
<body>
    <div class="card">
        <h1>درخواست تماس</h1>
        <p class="sub">اطلاعات خود را بگذارید تا همکاران ما به‌زودی با شما تماس بگیرند.</p>

        @if($submitted)
            <div class="success">سپاس‌گزاریم! درخواست شما دریافت شد — به‌زودی با شما تماس می‌گیریم.</div>
        @else
            @if($failed)
                <div class="error" role="alert">درخواست ثبت نشد. نام و شماره تلفن معتبر را وارد کنید و دوباره بفرستید.</div>
            @endif
            <form method="POST" action="{{ url('/api/leads') }}">
                @csrf
                <input type="hidden" name="integration_id" value="{{ $integration->id }}">
                <label for="name">نام و نام خانوادگی *</label>
                <input id="name" name="name" type="text" required maxlength="255">
                <label for="phone">تلفن *</label>
                <input id="phone" name="phone" type="tel" dir="ltr" required maxlength="32">
                <label for="email">ایمیل (اختیاری)</label>
                <input id="email" name="email" type="email" dir="ltr" maxlength="255">
                <label for="notes">به چه چیزی علاقه‌مندید؟ (اختیاری)</label>
                <textarea id="notes" name="notes" rows="3" maxlength="2000"></textarea>
                <button type="submit">ارسال درخواست</button>
            </form>
        @endif
    </div>
</body>
</html>
