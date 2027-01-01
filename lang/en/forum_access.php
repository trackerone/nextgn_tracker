<?php

declare(strict_types=1);

return [
    'staff_collision' => 'Migration stopped before changing forums. A forum named Staff already exists. Review its contents and access, resolve the name conflict, then run migrations again.',
    'unsafe_rollback' => 'Rollback stopped to protect restricted forums. Review Staff topics and other forum limits first.',
    'order' => 'The minimum write role must be at least the minimum read role.',
];
