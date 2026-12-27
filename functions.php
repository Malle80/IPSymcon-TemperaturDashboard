<?php

function TDASH_UpdateDashboard(int $InstanceID): void
{
    if (IPS_InstanceExists($InstanceID)) {
        IPS_RequestAction($InstanceID, 'UpdateDashboard', true);
    }
}
