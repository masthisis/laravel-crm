{{-- «یادداشت‌های لید» above a note form: Alpine list of `dlg.notes` ({id, subject, text, when, author?}). --}}
<div class="crm-leadnotes" x-show="dlg.notes && dlg.notes.length" x-cloak>
    <h4>یادداشت‌های لید</h4>
    <template x-for="n in dlg.notes" :key="n.id">
        <article class="crm-leadnote">
            <header><b x-text="n.subject"></b><span><template x-if="n.author"><span x-text="n.author + ' · '"></span></template><time x-text="n.when"></time></span></header>
            <p x-text="n.text"></p>
        </article>
    </template>
</div>
