<div class="crm-leadnotes">
    <h4>یادداشت‌های لید</h4>
    @foreach ($notes as $n)
        <article class="crm-leadnote">
            <header><b>{{ $n['subject'] }}</b><span>@isset($n['author']){{ $n['author'] }} · @endisset<time>{{ $n['when'] }}</time></span></header>
            <p>{{ $n['text'] }}</p>
        </article>
    @endforeach
</div>
