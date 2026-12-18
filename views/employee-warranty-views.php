<?php
// WarrantyController::getWarrantyDetails supplies the guarantee and supporting documents; attach/release actions go to the same controller.
use App\Helpers\EthiopianDateHelper;

$is_employee_warranty_page = true;
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$letterUrl = $baseUrl . '/employee-warranty-letter/' . rawurlencode($warranty['id']);
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$date = EthiopianDateHelper::parseGregorianDate(substr($warranty['created_at'] ?? '', 0, 10));
$startDateEth = $date ? EthiopianDateHelper::toEthCalendar($date->format('d'), $date->format('m'), $date->format('Y')) : null;
?>
<section class="content">
  <div class="container-fluid">
    <div class="card card-primary card-outline shadow-sm">
      <div class="card-header">
        <h3 class="card-title font-weight-bold">ዋስትና ማንሳት </h3>
        <div class="card-tools">
          <a href="<?= $escape($letterUrl) ?>" class="btn btn-outline-primary btn-sm" target="_blank" rel="noopener">
            <i class="fas fa-file-alt mr-1" aria-hidden="true"></i> ደብዳቤ
          </a>
          <a href="<?= $escape($baseUrl . '/employee-has-warranty') ?>" class="btn btn-secondary btn-sm" aria-label="ዝጋ">
            <i class="fas fa-times" aria-hidden="true"></i>
          </a>
        </div>
      </div>

      <div class="card-body">
        <form action="<?= $escape($baseUrl . '/employee-warranty-release-process') ?>"
              method="POST" 
              enctype="multipart/form-data" 
              id="warrantyEditForm"
              data-warranty-confirm="ይህን ዋስትና ማንሳት ይፈልጋሉ?">
         <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
         <input type="hidden" name="employee_id" value="<?= htmlspecialchars($employee['uuid'] ?? '') ?>">
         <input type="hidden" name="record_id" value="<?= htmlspecialchars($warranty['id'] ?? '') ?>">

          <div class="row border-bottom pb-3 mb-4">
            <div class="col-md-2 text-center">
              <div class="form-group">
                <label class="d-block">ፎቶ</label>
                <?php if (!empty($employee['employee_image'])): ?>
                    <img src="<?= $escape($baseUrl . '/serve-file?' . http_build_query(['file' => $employee['employee_image'], 'type' => 'image'])) ?>"
                         alt="Employee Photo" 
                         class="img-thumbnail rounded shadow-sm" 
                         style="width: 140px; height: 150px; object-fit: cover; border: 2px solid #dee2e6;">
                <?php else: ?>
                    <div class="img-thumbnail d-flex align-items-center justify-content-center bg-light" style="width: 140px; height: 150px; margin: 0 auto;">
                        <i class="fas fa-user-circle fa-5x text-muted"></i>
                    </div>
                <?php endif; ?>
              </div>
            </div>

            <div class="col-md-10">
              <div class="row">
                <div class="col-md-6">
                  <div class="form-group">
                    <label for="employee_name" class="text-primary">ሰራተኛ (Full Name)</label>
                    <input type="text" class="form-control bg-light font-weight-bold" id="employee_name"
                           value="<?= htmlspecialchars(trim(($employee['first_name'] ?? '') . ' ' . ($employee['father_name'] ?? '') . ' ' . ($employee['g_father_name'] ?? ''))) ?>" 
                           readonly>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="form-group">
                    <label for="employee_id_display" class="text-primary">የሰራተኛው መለያ ቁጥር</label>
                    <input type="text" class="form-control bg-light" id="employee_id_display" value="<?= htmlspecialchars($employee['employee_id'] ?? '') ?>" readonly>
                  </div>
                </div>
                
  <!-- To Whom (Institution) -->
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="to_whom">
                                    <i class="fas fa-building text-muted"></i> ተቋም / መስሪያ ቤት
                                </label>
                                <input type="text" name="to_whom" id="to_whom"
                                    class="form-control" placeholder="ለምሳሌ፡ ኢትዮጵያ ንግድ ባንክ" required value="<?= htmlspecialchars($warranty['to_whom'] ?? '') ?>" readonly>
                            </div>
                        </div>

                        <!-- The Person Being Guaranteed -->
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="the_person">
                                    <i class="fas fa-user-tie text-muted"></i> የሚዋሱት ሰው ስም
                                </label>
                                <input type="text" name="the_person" id="the_person"
                                    class="form-control" placeholder="ሙሉ ስም" required value="<?= htmlspecialchars($warranty['the_person'] ?? '') ?>" readonly>
                            </div>
                        </div>

                        <!-- Valid From -->
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="warranty_type">
                                     የዋስትና ዓይነት
                                </label>
                                <input type="text" name="warranty_type" id="warranty_type"
                                    class="form-control" required value="<?= htmlspecialchars($warranty['warranty_type'] ?? '') ?>" readonly>
                            </div>
                        </div>

 <div class="col-md-6">
              <div class="form-group">
                <label for="eth_start_date"><i class="far fa-calendar-check"></i> የተሰጥበት ቀን</label>
                <input type="text" class="form-control bg-light" id="eth_start_date" readonly
                       value="<?= !empty($startDateEth) ? EthiopianDateHelper::getMonthName($startDateEth['month']) . ' ' . $startDateEth['day'] . ' ' . $startDateEth['year'] : '' ?>" >
              </div>
            </div>
        
              </div>
            </div>
          </div>

          


          <div class="row">
    <div class="col-md-12">
        <div class="form-group p-3 border rounded bg-light">

            <div class="d-flex align-items-center gap-3">

                <!-- ── View existing file ─────────────────────── -->
                <?php if (!empty($warranty['file_url'])): ?>
                <div class="d-flex flex-column align-items-center" style="min-width: 160px;">
                    <label class="font-weight-bold mb-2 text-nowrap">
                        <i class="fas fa-file-pdf text-danger"></i> የዋስትና ሰነድ
                    </label>
                    <a href="<?= $escape($baseUrl . '/serve-file?' . http_build_query(['file' => $warranty['file_url'], 'type' => 'document'])) ?>"
                       target="_blank" rel="noopener"
                       class="btn btn-outline-info btn-sm w-100">
                        <i class="fas fa-eye"></i> ፋይሉን ይመልከቱ
                    </a>
                </div>

                <div class="vr mx-2" style="width: 1px; background-color: #dee2e6; align-self: stretch;"></div>
                <?php endif; ?>

                <!-- ── Upload new file ────────────────────────── -->
                <div class="d-flex flex-column flex-grow-1">
                    <label for="attachment" class="font-weight-bold mb-2">
                        <i class="fas fa-upload text-primary"></i> ዋስትና የተነሳበት ሰነድ
                    </label>
                    <div class="custom-file">
                        <input type="file" name="warranty_file" class="custom-file-input" id="attachment"
                               accept=".pdf,.jpeg,.jpg,.png" required>
                        <label class="custom-file-label" for="attachment">ሰነድ ይምረጡ...</label>
                    </div>
                </div>

            </div>

        </div>
    </div>
</div>

          <div class="row mt-4">
            <div class="col-md-12 d-flex justify-content-end">
                <a href="<?= $escape($baseUrl . '/employee-has-warranty') ?>" class="btn btn-default mr-2 px-4">
                    <i class="fas fa-times mr-1" aria-hidden="true"></i> ዝጋ
                </a>
                <button type="submit" class="btn btn-primary px-4">
                    <i class="fas fa-unlock-alt" aria-hidden="true"></i> ዋስትናውን አንሳ
                </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>
</section>
