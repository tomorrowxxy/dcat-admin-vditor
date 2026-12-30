<div class="dcat-vditor-preview" data-vditor-config="{{ $previewConfigJson }}">
    <div class="dcat-vditor-preview-render vditor-reset"></div>
    <textarea class="dcat-vditor-preview-source d-none">{{ $value }}</textarea>
</div>

<script require="{{ $assetAlias }}" init=".dcat-vditor-preview" once>
    if (window.DcatVditor) {
        window.DcatVditor.preview($this[0]);
    }
</script>
