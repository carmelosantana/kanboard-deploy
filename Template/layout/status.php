<?php // Status codes read as words: pending_approval becomes "pending approval". ?>
<span class="deploy-status deploy-status--<?= $this->text->e($status) ?>"><?= $this->text->e($label ?? t(str_replace('_', ' ', $status))) ?></span>
