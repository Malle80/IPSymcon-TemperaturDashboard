<?php

declare(strict_types=1);

class TemperaturDashboard extends IPSModule
{
    private const ARCHIVE_CONTROL_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('IndoorTemperatureVariableID', 0);
        $this->RegisterPropertyInteger('OutdoorTemperatureVariableID', 0);
        $this->RegisterPropertyInteger('ArchiveID', 0);
        $this->RegisterPropertyInteger('HistoryDays', 7);
        $this->RegisterPropertyInteger('RefreshSeconds', 60);
        $this->RegisterAttributeString('HTML', '');
        $this->RegisterTimer('UpdateDashboard', 0, 'TDASH_UpdateDashboard($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->RegisterMessage($this->ReadPropertyInteger('IndoorTemperatureVariableID'), VM_UPDATE);
        $this->RegisterMessage($this->ReadPropertyInteger('OutdoorTemperatureVariableID'), VM_UPDATE);
        $seconds = max(15, min(3600, $this->ReadPropertyInteger('RefreshSeconds')));
        $this->SetTimerInterval('UpdateDashboard', $seconds * 1000);
        $this->UpdateDashboard();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, string $Message, array $Data): void
    {
        if ($Message === VM_UPDATE) {
            $this->UpdateDashboard();
        }
    }

    public function UpdateDashboard(): void
    {
        $indoorID = $this->ReadPropertyInteger('IndoorTemperatureVariableID');
        $outdoorID = $this->ReadPropertyInteger('OutdoorTemperatureVariableID');
        $archiveID = $this->ReadPropertyInteger('ArchiveID');

        $data = [
            'indoor' => $this->ReadTemperature($indoorID),
            'outdoor' => $this->ReadTemperature($outdoorID),
            'indoorHistory' => $this->ReadHistory($archiveID, $indoorID),
            'outdoorHistory' => $this->ReadHistory($archiveID, $outdoorID)
        ];
        $this->SetAttributeString('HTML', $this->RenderDashboard($data));
    }

    private function ReadTemperature(int $variableID): ?float
    {
        if ($variableID <= 0 || !IPS_VariableExists($variableID)) {
            return null;
        }
        $value = GetValue($variableID);
        return is_numeric($value) ? (float) $value : null;
    }

    private function ReadHistory(int $archiveID, int $variableID): array
    {
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID) ||
            $variableID <= 0 || !IPS_VariableExists($variableID)) {
            return [];
        }

        $end = time();
        $days = max(1, min(365, $this->ReadPropertyInteger('HistoryDays')));
        $start = $end - ($days * 86400);
        $logged = @AC_GetLoggedValues($archiveID, $variableID, $start, $end, 0);
        if (!is_array($logged)) {
            return [];
        }

        $points = [];
        foreach ($logged as $entry) {
            if (isset($entry['TimeStamp'], $entry['Value']) && is_numeric($entry['Value'])) {
                $points[] = [
                    'time' => (int) $entry['TimeStamp'] * 1000,
                    'value' => round((float) $entry['Value'], 2)
                ];
            }
        }
        return $points;
    }

    private function RenderDashboard(array $data): string
    {
        $payload = json_encode($data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        if (!is_string($payload)) {
            $payload = '{"indoor":null,"outdoor":null,"indoorHistory":[],"outdoorHistory":[]}';
        }

        return '<!doctype html>
<html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
*{box-sizing:border-box}body{margin:0;padding:12px;font-family:Arial,sans-serif;color:var(--text,#e5e7eb);background:transparent}
.dashboard{display:grid;gap:12px}.values{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.card,.chart-card{padding:14px;border:1px solid rgba(148,163,184,.22);border-radius:14px;background:rgba(127,127,127,.08)}
.label{font-size:13px;opacity:.75;margin-bottom:8px}.value{font-size:clamp(25px,5vw,38px);font-weight:700;letter-spacing:-1px}
.unit{font-size:15px;font-weight:500;opacity:.7;margin-left:3px}.indoor .value{color:#f59e0b}.outdoor .value{color:#38bdf8}
.chart-title{font-size:15px;font-weight:600;margin-bottom:12px}canvas{display:block;width:100%;height:280px}
.legend{display:flex;gap:18px;flex-wrap:wrap;font-size:12px;opacity:.85;margin-top:8px}
.dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:6px}
.empty{font-size:13px;opacity:.65;padding:30px 4px;text-align:center}
@media(max-width:420px){body{padding:6px}.values{gap:6px}.card{padding:10px}.value{font-size:27px}canvas{height:220px}}
</style></head><body>
<div class="dashboard">
 <div class="values">
  <div class="card indoor"><div class="label">Drinnen</div><div class="value" id="indoorValue">–<span class="unit">°C</span></div></div>
  <div class="card outdoor"><div class="label">Draußen</div><div class="value" id="outdoorValue">–<span class="unit">°C</span></div></div>
 </div>
 <div class="chart-card"><div class="chart-title">Temperaturverlauf</div>
  <canvas id="temperatureChart"></canvas>
  <div class="legend"><span><i class="dot" style="background:#f59e0b"></i>Drinnen</span><span><i class="dot" style="background:#38bdf8"></i>Draußen</span></div>
  <div class="empty" id="emptyMessage" style="display:none">Für den gewählten Zeitraum sind keine Archivwerte vorhanden.</div>
 </div>
</div>
<script>
(function(){
 const data='+$payload+';
 const fmt=v=>v===null||v===undefined?'–':Number(v).toLocaleString('de-DE',{minimumFractionDigits:1,maximumFractionDigits:1});
 document.getElementById('indoorValue').innerHTML=fmt(data.indoor)+'<span class="unit">°C</span>';
 document.getElementById('outdoorValue').innerHTML=fmt(data.outdoor)+'<span class="unit">°C</span>';
 const canvas=document.getElementById('temperatureChart'),ctx=canvas.getContext('2d');
 const a=data.indoorHistory||[],b=data.outdoorHistory||[];
 if(!a.length&&!b.length)document.getElementById('emptyMessage').style.display='block';
 function draw(){
  const ratio=window.devicePixelRatio||1,w=canvas.clientWidth,h=canvas.clientHeight;
  canvas.width=w*ratio;canvas.height=h*ratio;ctx.setTransform(ratio,0,0,ratio,0,0);ctx.clearRect(0,0,w,h);
  const all=a.concat(b);if(!all.length)return;
  const minT=Math.min(...all.map(p=>p.time)),maxT=Math.max(...all.map(p=>p.time));
  let minV=Math.floor(Math.min(...all.map(p=>p.value))-1),maxV=Math.ceil(Math.max(...all.map(p=>p.value))+1);
  if(maxV-minV<4){const mid=(maxV+minV)/2;minV=Math.floor(mid-2);maxV=Math.ceil(mid+2);}
  const left=42,right=10,top=12,bottom=28,plotW=w-left-right,plotH=h-top-bottom;
  ctx.font='11px Arial';ctx.textAlign='right';ctx.textBaseline='middle';ctx.fillStyle='rgba(148,163,184,.9)';
  for(let i=0;i<=4;i++){const y=top+plotH*i/4,v=maxV-(maxV-minV)*i/4;ctx.fillText(v.toFixed(0)+'°',left-8,y);ctx.strokeStyle='rgba(148,163,184,.2)';ctx.beginPath();ctx.moveTo(left,y);ctx.lineTo(w-right,y);ctx.stroke();}
  const x=t=>left+(maxT===minT?.5:(t-minT)/(maxT-minT))*plotW,y=v=>top+(maxV-v)/(maxV-minV)*plotH;
  [[a,'#f59e0b'],[b,'#38bdf8']].forEach(([s,c])=>{if(!s.length)return;ctx.strokeStyle=c;ctx.lineWidth=2.2;ctx.lineJoin='round';ctx.lineCap='round';ctx.beginPath();s.forEach((p,i)=>{const px=x(p.time),py=y(p.value);if(i===0)ctx.moveTo(px,py);else ctx.lineTo(px,py);});ctx.stroke();});
  ctx.fillStyle='rgba(148,163,184,.9)';ctx.textBaseline='top';ctx.textAlign='left';ctx.fillText(new Date(minT).toLocaleDateString('de-DE'),left,h-bottom+8);
  ctx.textAlign='right';ctx.fillText(new Date(maxT).toLocaleDateString('de-DE'),w-right,h-bottom+8);
 }
 draw();window.addEventListener('resize',draw);
})();
</script></body></html>';
    }

    public function GetConfigurationForm(): string
    {
        $archiveOptions = [];
        foreach (IPS_GetInstanceListByModuleID(self::ARCHIVE_CONTROL_GUID) as $id) {
            $archiveOptions[] = ['caption' => IPS_GetName($id), 'value' => $id];
        }
        return json_encode([
            'elements' => [
                ['type' => 'SelectVariable', 'name' => 'IndoorTemperatureVariableID', 'caption' => 'Temperatur Drinnen'],
                ['type' => 'SelectVariable', 'name' => 'OutdoorTemperatureVariableID', 'caption' => 'Temperatur Draußen'],
                ['type' => 'Select', 'name' => 'ArchiveID', 'caption' => 'Archiv-Control', 'options' => $archiveOptions],
                ['type' => 'NumberSpinner', 'name' => 'HistoryDays', 'caption' => 'Zeitraum in Tagen', 'minimum' => 1, 'maximum' => 365],
                ['type' => 'NumberSpinner', 'name' => 'RefreshSeconds', 'caption' => 'Aktualisierung (Sekunden)', 'minimum' => 15, 'maximum' => 3600]
            ],
            'actions' => [
                ['type' => 'Button', 'caption' => 'Dashboard aktualisieren', 'onClick' => 'TDASH_UpdateDashboard($id);']
            ]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    public function GetDashboardHTML(): string
    {
        return $this->GetAttributeString('HTML');
    }
}
