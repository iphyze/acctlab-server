<?php

declare(strict_types=1);

// Reports operate only on the sanitized manifest, never on R2 credentials or keys.
// Minimal OOXML uses the ZIP extension already required by the export engine.
function documentAuditReportColumns(): array
{
    return [
        ['application','Application',18], ['module','Module',30], ['document_id','Document ID',16],
        ['owner_id','Record ID',16], ['owner_state','Record state',17], ['reference','Reference',28],
        ['po_number','PO number',30], ['purchase_number','Purchase number',24], ['supplier','Supplier',38],
        ['project_code','Project code / site',24], ['transaction_date','Transaction date',20],
        ['uploaded_at','Uploaded at (WAT)',32], ['uploaded_by_email','Uploaded by (email)',40],
        ['uploaded_by_user_id','Uploader ID',16], ['document_type','Document type',25],
        ['original_filename','Original filename',48], ['mime_type','MIME type',35], ['version_number','Version',12],
        ['status','Document status',20], ['file_size','Source bytes',18], ['download_status','Download status',24],
        ['download_detail','Download detail',58], ['zip_path','Path within ZIP',72], ['storage_provider','Storage provider',20],
    ];
}

function documentAuditReportReason(string $status): string
{
    return match ($status) {
        'EXPORTED'=>'Original document included in this archive.',
        'MISSING'=>'Storage object was not found.',
        'ACCESS_DENIED'=>'Storage rejected the retrieval request.',
        'SIZE_MISMATCH'=>'Retrieved size does not match recorded size.',
        'TYPE_MISMATCH'=>'Retrieved content type does not match recorded type.',
        'ETAG_MISMATCH'=>'Retrieved ETag does not match recorded ETag.',
        'INVALID_STORAGE_KEY'=>'Recorded storage reference is invalid for this application.',
        'INVALID_STORAGE_PROVIDER'=>'Recorded storage provider is not supported.',
        'RETRIEVAL_FAILED'=>'Storage retrieval did not complete successfully.',
        default=>'Document was not exported; review the recorded download status.',
    };
}

function documentAuditReportXml(string $value): string
{
    // OOXML reserves _xHHHH_ sequences. Escape literal occurrences before XML escaping.
    $value = preg_replace_callback('/_x[0-9a-f]{4}_/i', static fn ($m) => '_x005F_'.substr($m[0],1), $value) ?? '';
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
}

function documentAuditReportColumnName(int $index): string
{
    $name='';
    while ($index>0) { --$index; $name=chr(65+$index%26).$name; $index=intdiv($index,26); }
    return $name;
}

function documentAuditReportWorkbookEntries(array $rows, string $sheet): array
{
    $cols=documentAuditReportColumns(); $last=documentAuditReportColumnName(count($cols));
    $end=count($rows)+1;
    $prefix='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $pkg='http://schemas.openxmlformats.org/package/2006/relationships';
    $xml=$prefix.'<worksheet xmlns="'.$ns.'"><dimension ref="A1:'.$last.$end.'"/>'
        .'<sheetViews><sheetView workbookViewId="0"><pane xSplit="2" ySplit="1" topLeftCell="C2" activePane="bottomRight" state="frozen"/><selection pane="bottomRight" activeCell="C2" sqref="C2"/></sheetView></sheetViews>'
        .'<sheetFormatPr defaultRowHeight="18"/><cols>';
    foreach ($cols as $i=>$col) { $n=$i+1; $xml.='<col min="'.$n.'" max="'.$n.'" width="'.$col[2].'" customWidth="1"/>'; }
    $xml.='</cols><sheetData><row r="1" ht="28" customHeight="1">';
    foreach ($cols as $i=>$col) { $xml.='<c r="'.documentAuditReportColumnName($i+1).'1" s="1" t="inlineStr"><is><t>'.documentAuditReportXml($col[1]).'</t></is></c>'; }
    $xml.='</row>';
    foreach (array_values($rows) as $i=>$row) {
        $n=$i+2; $xml.='<row r="'.$n.'">';
        $status=(string)($row['download_status']??'');
        foreach ($cols as $j=>[$key,$label,$width]) {
            $val=$key==='download_detail'?documentAuditReportReason($status):($row[$key]??($key==='storage_provider'?'r2':''));
            $style=$i%2===0?2:3;
            if ($key==='download_status') { $style=$status==='EXPORTED'?4:5; }
            if ($key==='owner_state' && $val!=='' && $val!=='PRESENT') { $style=5; }
            $address=documentAuditReportColumnName($j+1).$n;
            // Identifiers, dates and all user-entered strings remain explicit text, preserving zeros and preventing formulas.
            if (in_array($key,['version_number','file_size'],true) && preg_match('/^\d{1,15}$/D',(string)$val)) {
                $xml.='<c r="'.$address.'" s="'.($i%2===0?6:7).'" t="n"><v>'.(string)$val.'</v></c>';
            } else {
                $xml.='<c r="'.$address.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.documentAuditReportXml((string)$val).'</t></is></c>';
            }
        }
        $xml.='</row>';
    }
    $xml.='</sheetData><autoFilter ref="A1:'.$last.$end.'"/></worksheet>';
    $styles=$prefix.'<styleSheet xmlns="'.$ns.'">'
        .'<fonts count="4"><font><sz val="11"/><name val="Calibri"/><color rgb="FF243447"/></font><font><b/><sz val="11"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font><font><b/><sz val="11"/><name val="Calibri"/><color rgb="FF166534"/></font><font><b/><sz val="11"/><name val="Calibri"/><color rgb="FF9A3412"/></font></fonts>'
        .'<fills count="6"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF234456"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF0F5F8"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFEDD5"/><bgColor indexed="64"/></patternFill></fill></fills>'
        .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="8">';
    foreach ([[0,0,0],[1,2,0],[0,0,0],[0,3,0],[2,4,0],[3,5,0],[0,0,3],[0,3,3]] as [$font,$fill,$format]) {
        $styles.='<xf numFmtId="'.$format.'" fontId="'.$font.'" fillId="'.$fill.'" borderId="0" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1" applyAlignment="1"><alignment vertical="center"/></xf>';
    }
    $styles.='</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    return [
        '[Content_Types].xml'=>$prefix.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels'=>$prefix.'<Relationships xmlns="'.$pkg.'"><Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml'=>$prefix.'<workbook xmlns="'.$ns.'" xmlns:r="'.$rel.'"><bookViews><workbookView/></bookViews><sheets><sheet name="'.documentAuditReportXml($sheet).'" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels'=>$prefix.'<Relationships xmlns="'.$pkg.'"><Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="'.$rel.'/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml'=>$styles,
        'xl/worksheets/sheet1.xml'=>$xml,
    ];
}

function documentAuditReportWorkbook(string $path, array $rows, string $sheet): string
{
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)!==true) { throw new RuntimeException('Unable to create Excel audit register.',503); }
    try {
        foreach (documentAuditReportWorkbookEntries($rows,$sheet) as $name=>$xml) {
            if (!$zip->addFromString($name,$xml)) { throw new RuntimeException('Unable to write Excel audit register.',503); }
        }
    } catch (Throwable $e) { $zip->unchangeAll(); $zip->close(); throw $e; }
    if (!$zip->close()) { throw new RuntimeException('Unable to finalize Excel audit register.',503); }
    $bytes=file_get_contents($path);
    if ($bytes===false || $bytes==='') { throw new RuntimeException('Unable to read Excel audit register.',503); }
    return $bytes;
}

function documentAuditReportPdfText(string $value): string
{
    // Standard PDF fonts are ASCII here; exact Unicode metadata remains in Excel/CSV/JSON.
    $value=preg_replace('/[^\x20-\x7E]/u','?',$value) ?? preg_replace('/[^\x20-\x7E]/','?',$value) ?? '';
    return $value;
}

function documentAuditReportPdfLiteral(string $value): string
{
    return str_replace(['\\','(',')'],['\\\\','\\(','\\)'],documentAuditReportPdfText($value));
}

function documentAuditReportPdf(array $summary, array $manifest): string
{
    $criteria=$summary['criteria']; $groups=[]; $reasons=[]; $unresolved=0; $bytes=0;
    foreach ($manifest as $row) {
        $key=(string)$row['application'].' / '.(string)$row['module'];
        $groups[$key]??=[0,0,0]; ++$groups[$key][0];
        $status=(string)$row['download_status']; ++$groups[$key][$status==='EXPORTED'?1:2];
        if ($status!=='EXPORTED') { $reasons[$status]=($reasons[$status]??0)+1; }
        if (($row['owner_state']??'')!=='PRESENT') { ++$unresolved; }
        $bytes+=(int)($row['file_size']??0);
    }
    ksort($groups); ksort($reasons);
    $part=isset($criteria['archive_part'])?'Archive part '.(int)$criteria['archive_part'].' of '.(int)$criteria['archive_parts']:'Single archive';
    $lines=[];
    $add=static function(string $line='',bool $bold=false) use (&$lines): void {
        foreach (explode("\n",wordwrap(documentAuditReportPdfText($line),86,"\n",true)) as $chunk) { $lines[]=[$chunk,$bold]; }
    };
    $add($part.' | Outcome: '.$summary['outcome'],true);
    if (isset($criteria['export_job_id'])) { $add('Job ID: '.$criteria['export_job_id']); }
    $add('Generated (UTC): '.$summary['generated_at_utc']);
    $add('Period: '.$criteria['start_date'].' to '.$criteria['end_date'].' (inclusive)');
    $add('Scope: '.$criteria['scope'].' | Date basis: '.$criteria['date_basis'].' | Timezone: '.$summary['timezone']);
    $add('Previous versions: '.(!empty($criteria['include_history'])?'Included':'Excluded'));
    $add('Supplier filter: '.(($criteria['supplier']??'')!==''?$criteria['supplier']:'All'));
    $add('Project / site filter: '.(($criteria['project_code']??'')!==''?$criteria['project_code']:'All'));
    $add('Selected modules: '.implode(', ',$criteria['modules']??[]));
    $add(); $add('ARCHIVE TOTALS (this part only)',true);
    $add('Matched: '.number_format($summary['matched_documents']).'   Exported: '.number_format($summary['exported_documents']).'   Unavailable: '.number_format($summary['unavailable_documents']));
    $add('Recorded source bytes: '.number_format($bytes).' | Non-present owners: '.number_format($unresolved));
    $add(); $add('BREAKDOWN BY APPLICATION / MODULE',true);
    $add(sprintf('%-55s %9s %9s %9s','Application / module','Matched','Exported','Unavail.'),true);
    foreach ($groups as $key=>[$total,$ok,$missing]) { $add(sprintf('%-55s %9d %9d %9d',$key,$total,$ok,$missing)); }
    if (!$groups) { $add('No matching documents.'); }
    if (!empty($summary['storage_providers'])) {
        $add(); $add('BREAKDOWN BY STORAGE PROVIDER',true);
        foreach ($summary['storage_providers'] as $provider=>$counts) {
            $label=match($provider) {'r2'=>'Cloudflare R2','sharepoint'=>'SharePoint',default=>'Unknown provider'};
            $add($label.': '.(int)$counts['matched_documents'].' matched / '.(int)$counts['exported_documents'].' exported / '.(int)$counts['unavailable_documents'].' unavailable');
        }
    }
    $add(); $add('UNAVAILABLE DOCUMENTS BY REASON',true);
    foreach ($reasons as $reason=>$count) { $add($reason.': '.number_format($count).' - '.documentAuditReportReason($reason)); }
    if (!$reasons) { $add('None in this archive.'); }
    $add(); $add('AUDITOR NOTES',true);
    $add('Document Register.xlsx lists every matched document in this archive.');
    $add('Unavailable Documents.xlsx lists failed retrievals, not documents that were never uploaded.');
    $add('Review all ZIP parts and unresolved record states before drawing audit conclusions.');
    $add('Non-ASCII characters in this PDF are shown as ?. Exact text is in the registers and JSON.');
    $pages=array_chunk($lines,42); $objects=[];
    $objects[1]='<< /Type /Catalog /Pages 2 0 R >>';
    $objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';
    $objects[4]='<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold >>';
    $kids=[];
    foreach ($pages as $i=>$page) {
        $pageId=5+$i*2; $streamId=$pageId+1; $kids[]=$pageId.' 0 R';
        $objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$streamId.' 0 R >>';
        $stream="0.137 0.267 0.337 rg 0 774 595 68 re f\n1 1 1 rg BT /F2 17 Tf 36 801 Td (DOCUMENT AUDIT - EXPORT SUMMARY) Tj ET\n";
        $stream.="0.14 0.20 0.26 rg\n";
        foreach ($page as $j=>[$line,$bold]) {
            $stream.='BT /F'.($bold?'2':'1').' 10 Tf 36 '.(748-15*$j).' Td ('.documentAuditReportPdfLiteral($line).") Tj ET\n";
        }
        $stream.='0.14 0.20 0.26 rg BT /F1 9 Tf 36 34 Td ('.documentAuditReportPdfLiteral('AcctLab / ProcureDesk | Confidential audit export | Page '.($i+1).' of '.count($pages)).") Tj ET\n";
        $objects[$streamId]='<< /Length '.strlen($stream).">>\nstream\n".$stream.'endstream';
    }
    $objects[2]='<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ',$kids).'] >>';
    ksort($objects); $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $offsets=[0];
    foreach ($objects as $id=>$object) { $offsets[$id]=strlen($pdf); $pdf.="$id 0 obj\n$object\nendobj\n"; }
    $xref=strlen($pdf); $pdf.='xref'."\n0 ".count($offsets)."\n0000000000 65535 f \n";
    foreach (array_slice($offsets,1) as $offset) { $pdf.=sprintf("%010d 00000 n \n",$offset); }
    return $pdf.'trailer'."\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
