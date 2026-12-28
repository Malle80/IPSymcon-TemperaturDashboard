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
        $this->RegisterPropertyInteger('RefreshSeconds', 60);
        $this->RegisterVariableString('HTML', 'TemperaturDashboard', '~HTMLBox', 10);
        $this->RegisterTimer('UpdateDashboard', 0, 'TDASH_UpdateDashboard($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->RegisterTemperatureHook();
        $this->RegisterMessage($this->ReadPropertyInteger('IndoorTemperatureVariableID'), VM_UPDATE);
        $this->RegisterMessage($this->ReadPropertyInteger('OutdoorTemperatureVariableID'), VM_UPDATE);
        $seconds = max(15, min(3600, $this->ReadPropertyInteger('RefreshSeconds')));
        $this->SetTimerInterval('UpdateDashboard', $seconds * 1000);
        $this->UpdateDashboard();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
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
            'indoorHistory' => $this->ReadHistory($archiveID, $indoorID, 1),
            'outdoorHistory' => $this->ReadHistory($archiveID, $outdoorID, 1),
            'indoorHourly' => $this->ReadHistory($archiveID, $indoorID, 0),
            'outdoorHourly' => $this->ReadHistory($archiveID, $outdoorID, 0)
        ];
        $this->SetValue('HTML', $this->RenderDashboard($data));
    }


    private function RegisterTemperatureHook(): void
    {
        $hook = '/hook/tdash-' . $this->InstanceID;
        $ids = IPS_GetInstanceListByModuleID('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
        if (count($ids) === 0) {
            $this->SendDebug('Webhook', 'WebHook Control nicht gefunden', 0);
            return;
        }
        $webHookID = $ids[0];
        $hooks = json_decode(IPS_GetProperty($webHookID, 'Hooks'), true);
        if (!is_array($hooks)) $hooks = [];
        foreach ($hooks as $index => $entry) {
            if (($entry['Hook'] ?? '') === $hook) {
                $hooks[$index]['TargetID'] = $this->InstanceID;
                IPS_SetProperty($webHookID, 'Hooks', json_encode($hooks));
                IPS_ApplyChanges($webHookID);
                return;
            }
        }
        $hooks[] = ['Hook' => $hook, 'TargetID' => $this->InstanceID];
        IPS_SetProperty($webHookID, 'Hooks', json_encode($hooks));
        IPS_ApplyChanges($webHookID);
    }

    public function ProcessHookData($JSONString = '')
    {
        $year = isset($_GET['year']) ? (int)$_GET['year'] : 0;
        $callback = isset($_GET['callback']) ? (string)$_GET['callback'] : '';
        if ($year < 1970 || $year > (int)date('Y') || !preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $callback)) {
            http_response_code(400);
            echo '/* invalid request */';
            return;
        }
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        $start = strtotime($year . '-01-01 00:00:00');
        $end = strtotime(($year + 1) . '-01-01 00:00:00');
        $data = [
            'year' => $year,
            'indoorHourly' => $this->ReadHistoryRange($archiveID, $this->ReadPropertyInteger('IndoorTemperatureVariableID'), 0, $start, $end),
            'outdoorHourly' => $this->ReadHistoryRange($archiveID, $this->ReadPropertyInteger('OutdoorTemperatureVariableID'), 0, $start, $end)
        ];
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo $callback . '(' . json_encode($data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . ');';
    }

    private function ReadHistoryRange(int $archiveID, int $variableID, int $aggregationLevel, int $start, int $end): array
    {
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID) || $variableID <= 0 || !IPS_VariableExists($variableID)) return [];
        $logged = @AC_GetAggregatedValues($archiveID, $variableID, $aggregationLevel, $start, $end, 0);
        if (!is_array($logged)) return [];
        $points = [];
        foreach ($logged as $entry) {
            if (isset($entry['TimeStamp'], $entry['Avg']) && is_numeric($entry['Avg'])) {
                $points[] = ['time' => (int)$entry['TimeStamp'] * 1000, 'value' => round((float)$entry['Avg'], 2)];
            }
        }
        return $points;
    }

    private function ReadTemperature(int $variableID): ?float
    {
        if ($variableID <= 0 || !IPS_VariableExists($variableID)) {
            return null;
        }
        $value = GetValue($variableID);
        return is_numeric($value) ? (float) $value : null;
    }

    private function ReadHistory(int $archiveID, int $variableID, int $aggregationLevel): array
    {
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID) ||
            $variableID <= 0 || !IPS_VariableExists($variableID)) {
            return [];
        }

        // Für Tages-/Wochenansichten stündliche Werte der letzten 14 Tage, sonst Tagesmittelwerte für zehn Jahre.
        $end = time();
        $start = $aggregationLevel === 0 ? strtotime('-14 days', $end) : strtotime('-10 years', $end);
        $logged = @AC_GetAggregatedValues($archiveID, $variableID, $aggregationLevel, $start, $end, 0);
        if (!is_array($logged)) {
            return [];
        }

        $points = [];
        foreach ($logged as $entry) {
            if (isset($entry['TimeStamp'], $entry['Avg']) && is_numeric($entry['Avg'])) {
                $points[] = [
                    'time' => (int) $entry['TimeStamp'] * 1000,
                    'value' => round((float) $entry['Avg'], 2)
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

        $html = <<<'HTML'
<!doctype html>
<html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
*{box-sizing:border-box}html,body{min-height:100%;background:#000!important}body{margin:0;padding:12px;font-family:Arial,sans-serif;color:#f3f4f6;background:#000!important}
.dashboard{display:grid;gap:12px;background:#000}.values{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.card,.chart-card{padding:14px;border:1px solid #303030;border-radius:14px;background:#111}
.label{font-size:13px;opacity:.8;margin-bottom:8px}.value{font-size:clamp(25px,5vw,38px);font-weight:700;letter-spacing:-1px}
.unit{font-size:15px;font-weight:500;opacity:.7;margin-left:3px}.indoor .value{color:#f59e0b}.outdoor .value{color:#38bdf8}
.chart-head{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px}.chart-title{font-size:16px;font-weight:600}.controls{display:flex;align-items:center;gap:7px}.controls select,.controls input,.controls button{font:inherit;font-size:15px;color:#f9fafb;background:#242424;border:1px solid #555;border-radius:8px;padding:10px 12px;min-height:42px}.controls select{min-width:145px}.controls button{cursor:pointer;min-width:42px;font-size:23px;line-height:18px;padding:8px}.controls input{max-width:175px;min-width:155px}canvas{display:block;width:100%;height:280px}
.legend{display:flex;gap:18px;flex-wrap:wrap;font-size:12px;opacity:.85;margin-top:8px}
.dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:6px}
.empty{font-size:13px;opacity:.65;padding:30px 4px;text-align:center}
@media(max-width:420px){body{padding:6px}.values{gap:6px}.card{padding:10px}.value{font-size:27px}.controls{gap:5px}.controls select,.controls input{font-size:14px;padding:9px 10px;min-height:40px}.controls select{min-width:125px}.controls input{min-width:135px;max-width:155px}canvas{height:220px}}
</style></head><body>
<div class="dashboard">
 <div class="values">
  <div class="card indoor"><div class="label">Drinnen</div><div class="value" id="indoorValue">–<span class="unit">°C</span></div></div>
  <div class="card outdoor"><div class="label">Draußen</div><div class="value" id="outdoorValue">–<span class="unit">°C</span></div></div>
 </div>
 <div class="chart-card"><div class="chart-head"><div class="chart-title">Temperaturverlauf</div>
  <div class="controls"><select id="rangeMode" aria-label="Zeitraum"><option value="day" selected>Täglich</option><option value="week">Wöchentlich</option><option value="month">Monatlich</option><option value="year">Jährlich</option><option value="tenyears">10 Jahre</option></select>
  <button type="button" id="prevPeriod" aria-label="Vorheriger Zeitraum">‹</button><input id="periodChoice" type="date" aria-label="Zeitraum auswählen"><button type="button" id="nextPeriod" aria-label="Nächster Zeitraum">›</button></div>
 </div>
  <canvas id="temperatureChart"></canvas>
  <div class="legend"><span><i class="dot" style="background:#f59e0b"></i>Drinnen</span><span><i class="dot" style="background:#38bdf8"></i>Draußen</span></div>
  <div class="empty" id="emptyMessage" style="display:none">Für den gewählten Zeitraum sind keine Archivwerte vorhanden.</div>
 </div>
</div>
<script>
(function(){
 const data=__PAYLOAD__;
 const fmt=v=>v===null||v===undefined?'–':Number(v).toLocaleString('de-DE',{minimumFractionDigits:1,maximumFractionDigits:1});
 document.getElementById('indoorValue').innerHTML=fmt(data.indoor)+'<span class="unit">°C</span>';
 document.getElementById('outdoorValue').innerHTML=fmt(data.outdoor)+'<span class="unit">°C</span>';
 const canvas=document.getElementById('temperatureChart'),ctx=canvas.getContext('2d');
 const indoorDaily=data.indoorHistory||[],outdoorDaily=data.outdoorHistory||[];
 let indoorHourly=data.indoorHourly||[],outdoorHourly=data.outdoorHourly||[];
 const loadedYears={};
 const hookPath='/hook/tdash-__INSTANCE_ID__';
 const mode=document.getElementById('rangeMode'),choice=document.getElementById('periodChoice');
 const now=new Date();let selected=new Date(now.getFullYear(),now.getMonth(),now.getDate());
 const pad=n=>String(n).padStart(2,'0'),iso=d=>d.getFullYear()+'-'+pad(d.getMonth()+1)+'-'+pad(d.getDate());
 function monday(d){const x=new Date(d);x.setDate(x.getDate()-((x.getDay()+6)%7));x.setHours(0,0,0,0);return x;}
 function setInput(){const m=mode.value;if(m==='month'){choice.type='month';choice.value=selected.getFullYear()+'-'+pad(selected.getMonth()+1);}else if(m==='year'||m==='tenyears'){choice.type='number';choice.min=now.getFullYear()-9;choice.max=now.getFullYear();choice.step='1';choice.value=selected.getFullYear();choice.setAttribute('aria-label',m==='tenyears'?'Endjahr':'Jahr');}else{choice.type='date';choice.value=iso(selected);choice.setAttribute('aria-label',m==='week'?'Woche auswählen':'Tag auswählen');}if(m==='day'||m==='week'){loadYear(selected.getFullYear(),draw);}else{draw();}}
 function readChoice(){if(mode.value==='month'&&choice.value){const p=choice.value.split('-');selected=new Date(+p[0],+p[1]-1,1);}else if((mode.value==='year'||mode.value==='tenyears')&&choice.value){selected=new Date(+choice.value,0,1);}else if(choice.value){selected=new Date(choice.value+'T12:00:00');}}
 function bounds(){let start,end;const m=mode.value;
  if(m==='day'){start=new Date(selected.getFullYear(),selected.getMonth(),selected.getDate());end=new Date(start);end.setDate(end.getDate()+1);}
  else if(m==='week'){start=monday(selected);end=new Date(start);end.setDate(end.getDate()+7);}
  else if(m==='month'){start=new Date(selected.getFullYear(),selected.getMonth(),1);end=new Date(selected.getFullYear(),selected.getMonth()+1,1);}
  else if(m==='year'){start=new Date(selected.getFullYear(),0,1);end=new Date(selected.getFullYear()+1,0,1);}
  else{start=new Date(selected.getFullYear()-9,0,1);end=new Date(selected.getFullYear()+1,0,1);}
  return [start.getTime(),end.getTime()];
 }
 function groupSeries(points,start,end,unit){const filtered=points.filter(p=>p.time>=start&&p.time<end);if(unit==='hour')return filtered;
  const groups=new Map();filtered.forEach(p=>{const d=new Date(p.time);let key;if(unit==='day')key=new Date(d.getFullYear(),d.getMonth(),d.getDate()).getTime();else key=new Date(d.getFullYear(),d.getMonth(),1).getTime();if(!groups.has(key))groups.set(key,{sum:0,count:0});const g=groups.get(key);g.sum+=p.value;g.count++;});
  return [...groups.entries()].map(([time,g])=>({time,value:g.sum/g.count})).sort((a,b)=>a.time-b.time);
 }
 function loadYear(year,after){
  if(loadedYears[year]){if(after)after();return;}
  const callback='TDASH_YEAR_'+year;
  window[callback]=result=>{
   delete window[callback];
   const script=document.getElementById('tdash-year-script');if(script)script.remove();
   if(result&&result.year===year){
    indoorHourly=indoorHourly.filter(p=>new Date(p.time).getFullYear()!==year).concat(result.indoorHourly||[]).sort((a,b)=>a.time-b.time);
    outdoorHourly=outdoorHourly.filter(p=>new Date(p.time).getFullYear()!==year).concat(result.outdoorHourly||[]).sort((a,b)=>a.time-b.time);
    loadedYears[year]=true;
   }
   if(after)after();
  };
  const script=document.createElement('script');script.id='tdash-year-script';
  script.onerror=()=>{delete window[callback];script.remove();document.getElementById('emptyMessage').style.display='block';};
  script.src=hookPath+'?year='+encodeURIComponent(year)+'&callback='+encodeURIComponent(callback);
  document.head.appendChild(script);
 }
 function draw(){
  const ratio=window.devicePixelRatio||1,w=canvas.clientWidth,h=canvas.clientHeight;if(!w||!h)return;
  canvas.width=w*ratio;canvas.height=h*ratio;ctx.setTransform(ratio,0,0,ratio,0,0);ctx.clearRect(0,0,w,h);
  const [start,end]=bounds();const useHourly=mode.value==='day'||mode.value==='week';
  const indoor=useHourly?indoorHourly:indoorDaily,outdoor=useHourly?outdoorHourly:outdoorDaily;
  let unit=useHourly?'hour':(mode.value==='month'?'day':'month');
  const a=groupSeries(indoor,start,end,unit),b=groupSeries(outdoor,start,end,unit),all=a.concat(b);
  document.getElementById('emptyMessage').style.display=all.length?'none':'block';if(!all.length)return;
  const minT=start,maxT=end-1;let minV=Math.floor(Math.min(...all.map(p=>p.value))-1),maxV=Math.ceil(Math.max(...all.map(p=>p.value))+1);
  if(maxV-minV<4){const mid=(maxV+minV)/2;minV=Math.floor(mid-2);maxV=Math.ceil(mid+2);}
  const left=42,right=10,top=12,bottom=30,plotW=w-left-right,plotH=h-top-bottom;
  ctx.font='11px Arial';ctx.textAlign='right';ctx.textBaseline='middle';ctx.fillStyle='rgba(148,163,184,.9)';
  for(let i=0;i<=4;i++){const y=top+plotH*i/4,v=maxV-(maxV-minV)*i/4;ctx.fillText(v.toFixed(0)+'°',left-8,y);ctx.strokeStyle='rgba(148,163,184,.2)';ctx.beginPath();ctx.moveTo(left,y);ctx.lineTo(w-right,y);ctx.stroke();}
  const x=t=>left+(t-start)/(end-start)*plotW,y=v=>top+(maxV-v)/(maxV-minV)*plotH;
  [[a,'#f59e0b'],[b,'#38bdf8']].forEach(([s,c])=>{if(!s.length)return;ctx.strokeStyle=c;ctx.lineWidth=2.2;ctx.lineJoin='round';ctx.lineCap='round';ctx.beginPath();s.forEach((p,i)=>{const px=x(p.time),py=y(p.value);if(i===0)ctx.moveTo(px,py);else ctx.lineTo(px,py);});ctx.stroke();});
  ctx.fillStyle='rgba(148,163,184,.9)';ctx.textBaseline='top';ctx.textAlign='left';ctx.fillText(new Date(start).toLocaleDateString('de-DE'),left,h-bottom+8);
  ctx.textAlign='right';ctx.fillText(new Date(end-1).toLocaleDateString('de-DE'),w-right,h-bottom+8);
 }
 mode.addEventListener('change',()=>setInput());choice.addEventListener('change',()=>{readChoice();draw();});
 document.getElementById('prevPeriod').addEventListener('click',()=>{const m=mode.value;if(m==='day')selected.setDate(selected.getDate()-1);else if(m==='week')selected.setDate(selected.getDate()-7);else if(m==='month')selected.setMonth(selected.getMonth()-1);else if(m==='year')selected.setFullYear(selected.getFullYear()-1);else selected.setFullYear(selected.getFullYear()-10);setInput();});
 document.getElementById('nextPeriod').addEventListener('click',()=>{const m=mode.value;if(m==='day')selected.setDate(selected.getDate()+1);else if(m==='week')selected.setDate(selected.getDate()+7);else if(m==='month')selected.setMonth(selected.getMonth()+1);else if(m==='year')selected.setFullYear(selected.getFullYear()+1);else selected.setFullYear(selected.getFullYear()+10);if(selected>now)selected=new Date(now.getFullYear(),now.getMonth(),now.getDate());setInput();});
 setInput();window.addEventListener('resize',draw);
})();
</script></body></html>
HTML;

        return str_replace(['__PAYLOAD__', '__INSTANCE_ID__'], [$payload, (string)$this->InstanceID], $html);
    }

    public function GetConfigurationForm(): string
    {
        $form = file_get_contents(__DIR__ . '/form.json');
        return $form === false ? '{"elements":[],"actions":[]}' : $form;
    }

    public function GetDashboardHTML(): string
    {
        return GetValueString($this->GetIDForIdent('HTML'));
    }
}
