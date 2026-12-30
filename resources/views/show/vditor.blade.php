<div class="dcat-vditor-preview">
    <div class="dcat-vditor-preview-render vditor-reset"></div>
    <textarea class="dcat-vditor-preview-source d-none">{{ $value }}</textarea>
</div>

<script require="{{ $assetAlias }}" init=".dcat-vditor-preview">
    if (window.DcatVditor) {
        window.DcatVditor.preview($this[0], {!! $previewConfigJson !!});
    }
</script>
