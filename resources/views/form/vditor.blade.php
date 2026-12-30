<div class="{{ $viewClass['form-group'] }}">

    <label class="{{ $viewClass['label'] }} control-label">{!! $label !!}</label>

    <div class="{{ $viewClass['field'] }}">

        @include('admin::form.error')

        <div {!! $attributes !!}>
            <div class="dcat-vditor-container"></div>
            <textarea class="dcat-vditor-textarea d-none" name="{{ $name }}" placeholder="{{ $placeholder }}" @if($isDisabled) disabled @endif>{{ $value }}</textarea>
        </div>

        @include('admin::form.help-block')

    </div>
</div>

<script require="{{ $assetAlias }}" init="{!! $selector !!}">
    if (window.DcatVditor) {
        window.DcatVditor.mount($this[0], {!! $vditorConfigJson !!});
    }
</script>
