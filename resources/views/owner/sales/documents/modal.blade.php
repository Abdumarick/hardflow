<style>
    html:has(#document-preview[open]) { overflow: hidden }
    #document-preview {
        width: min(960px, 96vw); height: 94vh; height: 94dvh; margin: auto;
        max-width: 100%; max-height: 100%; padding: 0; border: 0; border-radius: 16px;
        background: #edf1f7; color: #0f172a; box-shadow: 0 20px 70px #0f172a40;
    }
    #document-preview[open] { display: flex; flex-direction: column }
    #document-preview::backdrop { background: #0f172a99 }
    #document-preview .preview-bar {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        background: white; padding: 10px 16px; border-bottom: 1px solid #e2e8f0;
    }
    #document-preview button { padding: 7px 12px; border-radius: 8px; background: #eff6ff; color: #1e40af; font-weight: bold }
    #document-preview nav { max-height: 28vh; overflow: auto; border-radius: 0 }
    #document-preview [aria-current] { background: #1d4ed8; color: white }
    #document-preview .preview-body { position: relative; flex: 1; min-height: 0 }
    #document-preview iframe { width: 100%; height: 100%; border: 0 }
    #document-preview [role=status] { position: absolute; inset: 0; background: #edf1f7; padding: 32px; text-align: center }
    @media (max-width: 640px) {
        #document-preview { width: 100%; height: 100%; border-radius: 0 }
    }
</style>
<dialog id="document-preview" aria-labelledby="document-preview-title">
    <div class="preview-bar">
        <strong id="document-preview-title">{{ __('printing.preview_title') }}</strong>
        <button type="button" autofocus>{{ __('printing.close') }} &nbsp; ×</button>
    </div>
    <div class="preview-menu"></div>
    <div class="preview-body">
        <div role="status">{{ __('printing.loading') }}</div>
    </div>
</dialog>
<script data-cfasync="false" defer src="{{ \App\Http\Controllers\DocumentAssetController::url('preview') }}"></script>
