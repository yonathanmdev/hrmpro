<fieldset class="form-group mb-2 letter-header-choice">
  <legend class="small font-weight-bold mb-1">የደብዳቤና የቅጽ ራስጌ</legend>
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
  <div class="border rounded">
    <label class="d-flex align-items-center p-2 m-0 font-weight-normal">
      <input type="radio" name="letter_header_style" value="iso" required
             <?= ($selectedStyle ?? 'iso') !== 'regional' ? 'checked' : '' ?>>
      <i class="fas fa-table text-secondary text-center mx-2" style="width:28px" aria-hidden="true"></i>
      <span class="small"><strong>ISO</strong> ፡ የሰነድ ቁጥር፣ እትምና ገጽ ያለው ሰንጠረዥ</span>
    </label>
    <label class="d-flex align-items-center border-top p-2 m-0 font-weight-normal">
      <input type="radio" name="letter_header_style" value="regional"
             <?= ($selectedStyle ?? '') === 'regional' ? 'checked' : '' ?>>
      <img class="mx-2" width="28" height="28" alt=""
           src="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/public/images/region-logo.png') ?>">
      <span class="small"><strong>የአማራ ክልል</strong> ፡ በግራ የክልሉ ሎጎ፣ በቀኝ የመሥሪያ ቤቱ ሎጎ</span>
    </label>
  </div>
  <small class="form-text text-muted"><?= !empty($is_organization_page)
      ? 'ምርጫው ለዋናው መሥሪያ ቤት ብቻ ይሠራል።'
      : 'ምርጫው ለዚህ ቅርንጫፍ ብቻ ይሠራል።' ?></small>
</fieldset>
