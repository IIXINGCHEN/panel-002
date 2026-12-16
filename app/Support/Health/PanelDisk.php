<?php

namespace App\Support\Health;

class PanelDisk
{
    public function usedPercent(): ?int
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());

        return $free === false || ! $total ? null : (int) floor(($total - $free) * 100 / $total);
    }
}
