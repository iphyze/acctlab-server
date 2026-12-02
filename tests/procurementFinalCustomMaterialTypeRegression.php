<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/procurementLocalFinalPurchaseService.php';

function expectMaterialType(string $input, string $expected): void
{
    if (procurementLocalFinalValidateMaterialType($input) !== $expected) {
        throw new RuntimeException('Unexpected material type result.');
    }
}

expectMaterialType(' electrical ', 'Electrical');
expectMaterialType('  Civil materials  ', 'Civil materials');
expectMaterialType('Safety equipment', 'Safety equipment');
expectMaterialType(str_repeat('x', 255), str_repeat('x', 255));
foreach (['', '   ', str_repeat('x', 256)] as $invalid) {
    try {
        procurementLocalFinalValidateMaterialType($invalid);
        throw new LogicException('Invalid material type was accepted.');
    } catch (RuntimeException $exception) {
        if ($exception->getCode() !== 400) throw $exception;
    }
}
echo "Final Purchase custom material type: all assertions passed.\n";
