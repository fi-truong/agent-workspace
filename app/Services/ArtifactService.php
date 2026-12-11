<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\AiArtifact;
use App\Models\Conversation;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpWord\IOFactory as WordWriter;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Shared\Html as WordHtml;

class ArtifactService
{
    public function generate(User $user, ?Conversation $conversation, string $type, string $content, ?string $filename = null): AiArtifact
    {
        if (preg_match('/^code:([a-z0-9]+)$/', $type, $codeType) === 1
            && in_array($codeType[1], KnowledgeService::CHAT_CODE_EXTENSIONS, true)) {
            [, $mime, $binary] = $this->sourceCode($codeType[1], $content);
        } else {
            $base = 'ai-plus-document';
            [, $mime, $binary] = match ($type) {
                'excel' => $this->excel($base, $content),
                'word' => $this->word($base, $content),
                'powerpoint' => $this->powerpoint($base, $content),
                'pdf' => $this->pdf($base, $content),
                'html' => $this->html($base, $content),
                default => [$base.'.txt', 'text/plain', $content],
            };
        }
        $name = $this->filename($type, $content, $filename);
        $path = $user->id.'/'.Str::uuid().'/'.$name;
        if (! Storage::disk('ai-artifacts')->put($path, $binary)) {
            throw new \RuntimeException('The file could not be saved, so no download is available. Please try again or contact support if the problem continues.');
        }
        $artifact = AiArtifact::create(['user_id' => $user->id, 'conversation_id' => $conversation?->id, 'name' => $name, 'mime_type' => $mime, 'path' => $path, 'size' => strlen($binary)]);
        AdminAuditLog::record('ai_artifact.created', $artifact, ['name' => $name, 'mime_type' => $mime]);

        return $artifact;
    }

    /**
     * Apply exact, unique text replacements to the original source and save
     * the complete result. Untouched sections never pass through the model.
     *
     * @return array{artifact: AiArtifact, summary: string}
     */
    public function generatePatchedSourceCode(
        User $user,
        ?Conversation $conversation,
        string $extension,
        string $source,
        string $patchResponse,
        ?string $filename = null,
    ): array {
        if ($extension !== 'html' && ! in_array($extension, KnowledgeService::CHAT_CODE_EXTENSIONS, true)) {
            throw new \RuntimeException('This source file type cannot be edited.');
        }

        try {
            $payload = json_decode($patchResponse, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('I could not safely apply the code changes. No file was created; please try a more specific edit request.');
        }

        $edits = is_array($payload) ? ($payload['edits'] ?? null) : null;
        $summary = is_array($payload) ? ($payload['summary'] ?? null) : null;
        if (! is_array($edits) || $edits === [] || count($edits) > 50 || ! is_string($summary) || trim($summary) === '') {
            throw new \RuntimeException('I could not safely apply the code changes. No file was created; please try a more specific edit request.');
        }

        foreach ($edits as $edit) {
            if (! is_array($edit)
                || ! is_string($edit['find'] ?? null)
                || $edit['find'] === ''
                || mb_strlen($edit['find']) > 20_000
                || ! is_string($edit['replace'] ?? null)
                || mb_strlen($edit['replace']) > 50_000
                || substr_count($source, $edit['find']) !== 1) {
                throw new \RuntimeException('I could not match a code change to exactly one place in the original file. No file was created; please specify the section to change more precisely.');
            }

            $source = str_replace($edit['find'], $edit['replace'], $source);
        }

        $type = 'code:'.$extension;
        $name = $this->filename($type, '', $filename);
        $path = $user->id.'/'.Str::uuid().'/'.$name;
        if (! Storage::disk('ai-artifacts')->put($path, $source)) {
            throw new \RuntimeException('The updated file could not be saved, so no download is available. Please try again or contact support if the problem continues.');
        }
        $artifact = AiArtifact::create([
            'user_id' => $user->id,
            'conversation_id' => $conversation?->id,
            'name' => $name,
            'mime_type' => 'text/plain; charset=UTF-8',
            'path' => $path,
            'size' => strlen($source),
        ]);
        AdminAuditLog::record('ai_artifact.created', $artifact, ['name' => $name, 'mime_type' => $artifact->mime_type]);

        return ['artifact' => $artifact, 'summary' => trim($summary)];
    }

    private function filename(string $type, string $content, ?string $requestedName): string
    {
        $extension = match ($type) {
            'word' => 'docx',
            'excel' => 'xlsx',
            'powerpoint' => 'pptx',
            'pdf' => 'pdf',
            'html' => 'html',
            default => preg_match('/^code:([a-z0-9]+)$/', $type, $matches) === 1
                && ($matches[1] === 'html' || in_array($matches[1], KnowledgeService::CHAT_CODE_EXTENSIONS, true))
                    ? $matches[1]
                    : 'txt',
        };
        $requestedName = trim((string) $requestedName);
        $base = pathinfo($requestedName, PATHINFO_FILENAME);

        if ($base === '') {
            preg_match('/^#{1,6}\s+(.+)$/m', $content, $heading);
            $firstLine = collect(preg_split('/\R/', $content) ?: [])
                ->map(fn (string $line) => trim($line, "# -*\t"))
                ->first(fn (string $line) => $line !== '');
            $base = $heading[1] ?? $firstLine ?? 'ai-plus-document';
            $base = Str::slug($base);
            $base = $base !== '' ? Str::limit($base, 64, '') : 'ai-plus-document';

            return $base.'-'.now()->format('Y-m-d').'.'.$extension;
        }

        $base = Str::slug($base);
        $base = $base !== '' ? Str::limit($base, 80, '') : 'ai-plus-document';

        return $base.'.'.$extension;
    }

    private function excel(string $base, string $content): array
    {
        $s = new Spreadsheet;
        $sheet = $s->getActiveSheet();
        $sheet->setTitle('AI+ Export');
        $lines = preg_split('/\R/', $content) ?: [];
        $row = 1;
        $widestColumn = 1;

        for ($index = 0; $index < count($lines); $index++) {
            $line = trim($lines[$index]);
            if ($line === '') {
                $row++;

                continue;
            }

            if ($this->isMarkdownTableStart($lines, $index)) {
                $headers = $this->markdownTableCells($lines[$index]);
                $widestColumn = max($widestColumn, count($headers));
                $this->writeExcelRow($sheet, $row++, $headers, true);
                $index++; // separator row (---|---)

                while (isset($lines[$index + 1]) && str_contains($lines[$index + 1], '|')) {
                    $cells = $this->markdownTableCells($lines[++$index]);
                    if ($cells === []) {
                        break;
                    }
                    $widestColumn = max($widestColumn, count($cells));
                    $this->writeExcelRow($sheet, $row++, $cells);
                }
                $row++;

                continue;
            }

            $heading = preg_match('/^#{1,6}\s+(.+)$/u', $line, $matches) === 1;
            $text = $this->markdownPlainText($heading ? $matches[1] : $line);
            $sheet->setCellValue('A'.$row, $text);
            $sheet->getStyle('A'.$row)->getAlignment()->setWrapText(true);
            if ($heading) {
                $sheet->getStyle('A'.$row)->getFont()->setBold(true)->setSize(14);
                $sheet->getStyle('A'.$row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAF4F1');
            }
            $row++;
        }

        for ($column = 1; $column <= $widestColumn; $column++) {
            $letter = Coordinate::stringFromColumnIndex($column);
            $sheet->getColumnDimension($letter)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($s))->save($tmp);
        $b = file_get_contents($tmp);
        @unlink($tmp);

        return [$base.'.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $b];
    }

    private function word(string $base, string $content): array
    {
        $w = new PhpWord;
        $w->setDefaultFontName('Aptos');
        $w->setDefaultFontSize(11);
        $section = $w->addSection([
            'marginTop' => 1000,
            'marginBottom' => 1000,
            'marginLeft' => 1100,
            'marginRight' => 1100,
        ]);

        // AI replies are Markdown in the chat UI. Convert the same Markdown to
        // safe HTML first so Word preserves headings, paragraphs, lists, bold
        // text and tables instead of showing raw #, ** and | characters.
        WordHtml::addHtml($section, $this->wordCompatibleHtml($content), false, false);

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        WordWriter::createWriter($w, 'Word2007')->save($tmp);
        $this->repairOfficeXmlEntities($tmp);
        $b = file_get_contents($tmp);
        @unlink($tmp);

        return [$base.'.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $b];
    }

    /**
     * PhpWord's HTML bridge can place a literal ampersand from Markdown text
     * into a Word XML text node. The .docx archive remains a valid ZIP, but
     * Microsoft Word rejects its malformed XML. Repair bare entities in every
     * XML part after PhpWord writes the package.
     */
    private function repairOfficeXmlEntities(string $path): void
    {
        $archive = new \ZipArchive;

        if ($archive->open($path) !== true) {
            return;
        }

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = $archive->getNameIndex($index);

            if ($name === false || ! str_ends_with($name, '.xml')) {
                continue;
            }

            $xml = $archive->getFromIndex($index);
            if ($xml === false) {
                continue;
            }

            $repaired = preg_replace(
                '/&(?!#(?:[0-9]+|x[0-9a-fA-F]+);|[a-zA-Z][a-zA-Z0-9]+;)/',
                '&amp;',
                $xml,
            );

            if ($repaired !== null && $repaired !== $xml) {
                $archive->addFromString($name, $repaired);
            }
        }

        $archive->close();
    }

    private function pdf(string $base, string $content): array
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:DejaVu Sans,sans-serif;color:#1f2937;font-size:11px;line-height:1.55}'
            .'h1{font-size:22px;color:#1f5d50;margin:0 0 14px}h2{font-size:17px;color:#1f5d50;margin-top:20px}'
            .'h3{font-size:14px;margin-top:16px}table{width:100%;border-collapse:collapse;margin:12px 0}'
            .'th{background:#1f5d50;color:#fff;font-weight:bold}th,td{border:1px solid #cbd5d1;padding:7px;text-align:left}'
            .'blockquote{border-left:3px solid #dca52e;padding-left:10px;color:#475569}code{font-family:monospace;background:#f1f5f9;padding:2px 4px}'
            .'</style></head><body>'.$this->markdownHtml($content).'</body></html>';

        return [$base.'.pdf', 'application/pdf', Pdf::loadHTML($html)->output()];
    }

    /** Build a small, standards-based PowerPoint package without a new runtime dependency. */
    private function powerpoint(string $base, string $content): array
    {
        $slides = $this->presentationSlides($content);
        $tmp = tempnam(sys_get_temp_dir(), 'pptx');
        $archive = new \ZipArchive;

        if ($archive->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The PowerPoint file could not be created. Please try again.');
        }

        $archive->addFromString('[Content_Types].xml', $this->presentationContentTypes(count($slides)));
        $archive->addFromString('_rels/.rels', $this->presentationRootRelationships());
        $archive->addFromString('ppt/presentation.xml', $this->presentationDocument(count($slides)));
        $archive->addFromString('ppt/_rels/presentation.xml.rels', $this->presentationRelationships(count($slides)));
        $archive->addFromString('ppt/slideMasters/slideMaster1.xml', $this->presentationMaster());
        $archive->addFromString('ppt/slideMasters/_rels/slideMaster1.xml.rels', $this->presentationMasterRelationships());
        $archive->addFromString('ppt/slideLayouts/slideLayout1.xml', $this->presentationLayout());
        $archive->addFromString('ppt/slideLayouts/_rels/slideLayout1.xml.rels', $this->presentationLayoutRelationships());
        $archive->addFromString('ppt/theme/theme1.xml', $this->presentationTheme());

        foreach ($slides as $index => $slide) {
            $archive->addFromString('ppt/slides/slide'.($index + 1).'.xml', $this->presentationSlide($slide['title'], $slide['lines']));
            $archive->addFromString('ppt/slides/_rels/slide'.($index + 1).'.xml.rels', $this->presentationSlideRelationships());
        }

        $archive->close();
        $binary = file_get_contents($tmp);
        @unlink($tmp);

        if (! is_string($binary) || $binary === '') {
            throw new \RuntimeException('The PowerPoint file could not be created. Please try again.');
        }

        return [$base.'.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', $binary];
    }

    /** @return list<array{title: string, lines: list<array{text: string, bullet: bool}>}> */
    private function presentationSlides(string $content): array
    {
        $slides = [];
        $title = '';
        $lines = [];
        $flush = function () use (&$slides, &$title, &$lines): void {
            if ($title !== '' || $lines !== []) {
                $slides[] = ['title' => $title !== '' ? $title : 'Presentation', 'lines' => $lines];
                $title = '';
                $lines = [];
            }
        };

        foreach (preg_split('/\R/u', trim($content)) ?: [] as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || preg_match('/^```/', $line) === 1) {
                continue;
            }
            if (preg_match('/^#{1,6}\s+(.+)$/u', $line, $matches) === 1) {
                $flush();
                $title = trim($matches[1], " \t#");

                continue;
            }
            if (preg_match('/^---+$/', $line) === 1) {
                $flush();

                continue;
            }

            $bullet = preg_match('/^(?:[-*+] |\d+[.)] )(.+)$/u', $line, $matches) === 1;
            $text = $bullet ? $matches[1] : $line;
            $text = trim(preg_replace('/[*_`]/u', '', $text) ?? $text);
            if ($text !== '') {
                $lines[] = ['text' => $text, 'bullet' => $bullet];
            }
        }
        $flush();

        if ($slides === []) {
            $slides[] = ['title' => 'Presentation', 'lines' => [['text' => trim(strip_tags($content)), 'bullet' => false]]];
        }

        return $slides;
    }

    /** @param list<array{text: string, bullet: bool}> $lines */
    private function presentationSlide(string $title, array $lines): string
    {
        $title = htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $body = '';
        foreach ($lines as $line) {
            $text = htmlspecialchars($line['text'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $paragraphProperties = $line['bullet'] ? '<a:pPr lvl="0"><a:buChar char="•"/></a:pPr>' : '<a:pPr><a:buNone/></a:pPr>';
            $body .= '<a:p>'.$paragraphProperties.'<a:r><a:rPr lang="vi-VN" dirty="0" sz="2000"><a:solidFill><a:srgbClr val="263B36"/></a:solidFill><a:latin typeface="Aptos"/></a:rPr><a:t xml:space="preserve">'.$text.'</a:t></a:r><a:endParaRPr lang="vi-VN" sz="2000"/></a:p>';
        }
        if ($body === '') {
            $body = '<a:p><a:endParaRPr lang="vi-VN" sz="2000"/></a:p>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:bg><p:bgPr><a:solidFill><a:srgbClr val="F4F8F6"/></a:solidFill><a:effectLst/></p:bgPr></p:bg><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            .'<p:sp><p:nvSpPr><p:cNvPr id="2" name="Title"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr><p:spPr><a:xfrm><a:off x="548640" y="365760"/><a:ext cx="10972800" cy="914400"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/><a:ln><a:noFill/></a:ln></p:spPr><p:txBody><a:bodyPr wrap="square" lIns="0" rIns="0" tIns="0" bIns="0" anchor="ctr"/><a:lstStyle/><a:p><a:pPr/><a:r><a:rPr lang="vi-VN" dirty="0" sz="3000" b="1"><a:solidFill><a:srgbClr val="1F5D50"/></a:solidFill><a:latin typeface="Aptos Display"/></a:rPr><a:t>'.$title.'</a:t></a:r><a:endParaRPr lang="vi-VN" sz="3000"/></a:p></p:txBody></p:sp>'
            .'<p:sp><p:nvSpPr><p:cNvPr id="3" name="Content"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr><p:spPr><a:xfrm><a:off x="731520" y="1554480"/><a:ext cx="10789920" cy="4572000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/><a:ln><a:noFill/></a:ln></p:spPr><p:txBody><a:bodyPr wrap="square" lIns="0" rIns="0" tIns="0" bIns="0" anchor="t"/><a:lstStyle/>'.$body.'</p:txBody></p:sp>'
            .'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>';
    }

    private function presentationContentTypes(int $slideCount): string
    {
        $slides = '';
        for ($index = 1; $index <= $slideCount; $index++) {
            $slides .= '<Override PartName="/ppt/slides/slide'.$index.'.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/><Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/><Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/><Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'.$slides.'</Types>';
    }

    private function presentationRootRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/></Relationships>';
    }

    private function presentationDocument(int $slideCount): string
    {
        $slides = '';
        for ($index = 1; $index <= $slideCount; $index++) {
            $slides .= '<p:sldId id="'.(255 + $index).'" r:id="rId'.($index + 1).'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst><p:sldIdLst>'.$slides.'</p:sldIdLst><p:sldSz cx="12192000" cy="6858000" type="wide"/><p:notesSz cx="6858000" cy="9144000"/></p:presentation>';
    }

    private function presentationRelationships(int $slideCount): string
    {
        $relationships = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="slideMasters/slideMaster1.xml"/>';
        for ($index = 1; $index <= $slideCount; $index++) {
            $relationships .= '<Relationship Id="rId'.($index + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide'.$index.'.xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relationships.'</Relationships>';
    }

    private function presentationMaster(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:sldMaster xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr></p:spTree></p:cSld><p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/><p:sldLayoutIdLst><p:sldLayoutId id="1" r:id="rId1"/></p:sldLayoutIdLst><p:txStyles><p:titleStyle/><p:bodyStyle/><p:otherStyle/></p:txStyles></p:sldMaster>';
    }

    private function presentationMasterRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="../theme/theme1.xml"/></Relationships>';
    }

    private function presentationLayout(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:sldLayout xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" type="blank" preserve="1"><p:cSld name="Blank"><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr></p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>';
    }

    private function presentationLayoutRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="../slideMasters/slideMaster1.xml"/></Relationships>';
    }

    private function presentationSlideRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/></Relationships>';
    }

    private function presentationTheme(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="AI+"><a:themeElements><a:clrScheme name="AI+"><a:dk1><a:srgbClr val="263B36"/></a:dk1><a:lt1><a:srgbClr val="FFFFFF"/></a:lt1><a:dk2><a:srgbClr val="1F5D50"/></a:dk2><a:lt2><a:srgbClr val="F4F8F6"/></a:lt2><a:accent1><a:srgbClr val="1F5D50"/></a:accent1><a:accent2><a:srgbClr val="DCA52E"/></a:accent2><a:accent3><a:srgbClr val="51756B"/></a:accent3><a:accent4><a:srgbClr val="7DA99D"/></a:accent4><a:accent5><a:srgbClr val="A6C6BD"/></a:accent5><a:accent6><a:srgbClr val="EAF4F1"/></a:accent6><a:hlink><a:srgbClr val="0563C1"/></a:hlink><a:folHlink><a:srgbClr val="954F72"/></a:folHlink></a:clrScheme><a:fontScheme name="AI+"><a:majorFont><a:latin typeface="Aptos Display"/></a:majorFont><a:minorFont><a:latin typeface="Aptos"/></a:minorFont></a:fontScheme><a:fmtScheme name="AI+"><a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst><a:lnStyleLst><a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst><a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst><a:bgFillStyleLst><a:solidFill><a:schemeClr val="lt1"/></a:solidFill></a:bgFillStyleLst></a:fmtScheme></a:themeElements></a:theme>';
    }

    private function html(string $base, string $content): array
    {
        if (preg_match('/```html\s*\n(.*?)```/is', $content, $match)) {
            return [$base.'.html', 'text/html; charset=UTF-8', trim($match[1])];
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>AI+ Export</title><style>'
            .'body{margin:0;background:#f4f8f6;color:#21332f;font:16px/1.6 Inter,Arial,sans-serif}.document{max-width:900px;margin:48px auto;padding:48px;background:#fff;border:1px solid #d7e4df;border-radius:16px;box-shadow:0 12px 35px rgba(25,65,54,.08)}'
            .'h1,h2,h3{color:#1f5d50;line-height:1.25}h1{font-size:2rem}h2{margin-top:2rem}table{width:100%;border-collapse:collapse;margin:1rem 0}th{background:#1f5d50;color:#fff}th,td{padding:10px;border:1px solid #d7e4df;text-align:left}blockquote{margin:1rem 0;border-left:4px solid #dca52e;padding:.25rem 1rem;background:#fffaf0}code{background:#eef5f2;padding:.1rem .3rem;border-radius:4px}pre{overflow:auto;padding:1rem;background:#182b27;color:#edf7f3;border-radius:8px}'
            .'</style></head><body><main class="document">'.$this->markdownHtml($content).'</main></body></html>';

        return [$base.'.html', 'text/html; charset=UTF-8', $html];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function sourceCode(string $extension, string $content): array
    {
        $language = app(KnowledgeService::class)->sourceCodeLanguage($extension);
        $labels = array_unique([$language, $extension]);
        $alternation = implode('|', array_map(fn (string $label): string => preg_quote($label, '/'), $labels));
        $pattern = '/```(?:'.$alternation.')\s*\R(.*?)```/is';
        $source = preg_match($pattern, $content, $matches) === 1 ? trim($matches[1]) : trim($content);

        return ['ai-plus-source-code.'.$extension, 'text/plain; charset=UTF-8', $source];
    }

    private function markdownHtml(string $content): string
    {
        $markdown = new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        $html = $markdown->convert($content)->getContent();

        // Generated documents never need remote images; excluding them avoids
        // network access while the PDF/Word renderer processes AI output.
        return preg_replace('#<img\\b[^>]*>#i', '', $html) ?? $html;
    }

    /**
     * CommonMark emits valid HTML5, where list items may omit closing tags.
     * PhpWord parses with loadXML instead of an HTML parser, so normalize the
     * fragment to balanced XML before passing it to PhpWord.
     */
    private function wordCompatibleHtml(string $content): string
    {
        $html = $this->markdownHtml($content);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        try {
            if (! $dom->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET)) {
                throw new \RuntimeException('Không thể chuyển nội dung tài liệu thành Word.');
            }

            $body = $dom->getElementsByTagName('body')->item(0);
            if (! $body) {
                throw new \RuntimeException('Không thể đọc nội dung tài liệu để tạo Word.');
            }

            $normalized = '';
            foreach ($body->childNodes as $node) {
                $normalized .= $dom->saveXML($node);
            }

            return $normalized;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @param array<int, string> $lines */
    private function isMarkdownTableStart(array $lines, int $index): bool
    {
        return isset($lines[$index + 1])
            && str_contains($lines[$index], '|')
            && preg_match('/^\\s*\\|?\\s*:?-{3,}:?\\s*(?:\\|\\s*:?-{3,}:?\\s*)+\\|?\\s*$/', $lines[$index + 1]) === 1;
    }

    /** @return array<int, string> */
    private function markdownTableCells(string $line): array
    {
        $line = trim($line);
        $line = trim($line, '|');

        return $line === '' ? [] : array_map(fn (string $cell): string => $this->markdownPlainText(trim($cell)), explode('|', $line));
    }

    /** @param array<int, string> $cells */
    private function writeExcelRow($sheet, int $row, array $cells, bool $header = false): void
    {
        foreach ($cells as $index => $cell) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);
            $coordinate = $letter.$row;
            // AI-generated strings beginning with =, +, - or @ must stay
            // text when the workbook is opened, never executable formulas.
            $sheet->setCellValueExplicit($coordinate, $cell, DataType::TYPE_STRING);
            $sheet->getStyle($coordinate)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $sheet->getStyle($coordinate)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('D5E2DD');
            if ($header) {
                $sheet->getStyle($coordinate)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
                $sheet->getStyle($coordinate)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F5D50');
            }
        }
    }

    private function markdownPlainText(string $text): string
    {
        $text = preg_replace('/!?(?:\\[([^\\]]*)\\])\\([^\\)]*\\)/u', '$1', $text) ?? $text;
        $text = preg_replace('/(\\*\\*|__|`|~~|\\*|_)/u', '', $text) ?? $text;
        $text = preg_replace('/^(?:[-*+] |\\d+\\. )/u', '', $text) ?? $text;

        return trim(strip_tags($text));
    }
}
