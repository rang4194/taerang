<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * xlsx 읽기·고쳐 쓰기 (composer·PhpSpreadsheet 없이 ZipArchive + DOM 만 사용, FTP 업로드만으로 동작)
 *
 * - read(): [시트명 => [행번호(1부터) => [열번호(1부터) => 문자열 값]]]
 * - patch(): 원본은 그대로 두고 복사본에 셀 값 쓰기·행 빼기. 서식·병합·다른 시트는 원본 그대로 유지된다
 *   (더존 SmartA 10 / 위하고 T 공식 업로드 서식은 "서식을 변형하면 변환되지 않을 수 있음" 이라 통째로 다시 만들지 않는다)
 */
class Xlsx
{
	public const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	public const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	public const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

	public static function isAvailable(): bool
	{
		return class_exists('\\ZipArchive') && class_exists('\\DOMDocument');
	}

	/**
	 * 시트 이름 => zip 안 경로
	 */
	public static function sheetPaths(\ZipArchive $zip): array
	{
		$workbook_xml = $zip->getFromName('xl/workbook.xml');
		$rels_xml = $zip->getFromName('xl/_rels/workbook.xml.rels');
		if ($workbook_xml === false || $rels_xml === false)
		{
			throw new \Exception('엑셀 파일 구조를 인식할 수 없습니다. .xlsx 형식인지 확인해 주세요.');
		}

		$targets = [];
		$rels = self::_loadXml($rels_xml);
		foreach ($rels->getElementsByTagNameNS(self::NS_PKG_REL, 'Relationship') as $rel)
		{
			$target = $rel->getAttribute('Target');
			$target = strpos($target, '/') === 0 ? ltrim($target, '/') : 'xl/' . $target;
			$targets[$rel->getAttribute('Id')] = $target;
		}

		$paths = [];
		$wb = self::_loadXml($workbook_xml);
		foreach ($wb->getElementsByTagNameNS(self::NS_MAIN, 'sheet') as $sheet)
		{
			$rid = $sheet->getAttributeNS(self::NS_REL, 'id');
			if (isset($targets[$rid]))
			{
				$paths[$sheet->getAttribute('name')] = $targets[$rid];
			}
		}
		return $paths;
	}

	/**
	 * 통합문서 읽기
	 *
	 * @throws \Exception
	 */
	public static function read(string $path): array
	{
		if (!self::isAvailable())
		{
			throw new \Exception('서버에 PHP zip·dom 확장이 없어 엑셀을 읽을 수 없습니다. 호스팅 설정에서 켜 주세요.');
		}
		$zip = new \ZipArchive();
		if ($zip->open($path) !== true)
		{
			throw new \Exception('엑셀(xlsx) 파일을 열 수 없습니다. (.xls 구버전은 엑셀에서 .xlsx 로 다시 저장해 주세요)');
		}
		try
		{
			$shared = [];
			$shared_xml = $zip->getFromName('xl/sharedStrings.xml');
			if ($shared_xml !== false)
			{
				$doc = self::_loadXml($shared_xml);
				foreach ($doc->documentElement->childNodes as $si)
				{
					if ($si instanceof \DOMElement && $si->localName === 'si')
					{
						$shared[] = self::_text($si);
					}
				}
			}

			$sheets = [];
			foreach (self::sheetPaths($zip) as $name => $sheet_path)
			{
				$xml = $zip->getFromName($sheet_path);
				$sheets[$name] = $xml === false ? [] : self::_parseSheet($xml, $shared);
			}
			return $sheets;
		}
		finally
		{
			$zip->close();
		}
	}

	/**
	 * 복사본 만들기: $src 를 $dest 로 복사한 뒤 $sheet_name 시트에
	 *  - $cells ['A3' => '0001', ...] 문자열로 쓰기 (사원코드 앞자리 0 유지)
	 *  - $remove_rows [6, ...] 행 빼기 (마지막 행들만 허용: 아래 행을 당기지 않아도 되게)
	 *
	 * @throws \Exception
	 */
	public static function patch(string $src, string $dest, string $sheet_name, array $cells, array $remove_rows = [], int $truncate_from = 0): void
	{
		if (!copy($src, $dest))
		{
			throw new \Exception('결과 파일을 만들 수 없습니다.');
		}
		if (!$cells && !$remove_rows && $truncate_from <= 0)
		{
			return;
		}

		$zip = new \ZipArchive();
		if ($zip->open($dest) !== true)
		{
			throw new \Exception('결과 파일을 열 수 없습니다.');
		}
		try
		{
			$paths = self::sheetPaths($zip);
			if (!isset($paths[$sheet_name]))
			{
				throw new \Exception('시트를 찾을 수 없습니다: ' . $sheet_name);
			}
			$sheet_path = $paths[$sheet_name];
			$doc = self::_loadXml($zip->getFromName($sheet_path));
			$sheet_data = $doc->getElementsByTagNameNS(self::NS_MAIN, 'sheetData')->item(0);
			if (!$sheet_data)
			{
				throw new \Exception('시트 내용이 비어 있습니다: ' . $sheet_name);
			}

			$rows = [];
			foreach ($sheet_data->childNodes as $row)
			{
				if ($row instanceof \DOMElement && $row->localName === 'row')
				{
					$rows[(int)$row->getAttribute('r')] = $row;
				}
			}

			// $truncate_from 행부터 아래를 모두 뺌 (빈 행 포함)
			if ($truncate_from > 0)
			{
				foreach (array_keys($rows) as $rn)
				{
					if ($rn >= $truncate_from)
					{
						$remove_rows[] = $rn;
					}
				}
				$remove_rows = array_values(array_unique($remove_rows));
			}

			foreach ($cells as $ref => $value)
			{
				[$col, $r] = self::parseRef($ref);
				if (!isset($rows[$r]))
				{
					$row = $doc->createElementNS(self::NS_MAIN, 'row');
					$row->setAttribute('r', (string)$r);
					$after = null;
					foreach ($rows as $rn => $existing)
					{
						if ($rn > $r)
						{
							$after = $existing;
							break;
						}
					}
					$after ? $sheet_data->insertBefore($row, $after) : $sheet_data->appendChild($row);
					$rows[$r] = $row;
					ksort($rows);
				}
				self::_setCell($doc, $rows[$r], $col, $r, is_int($value) || is_float($value) ? $value : (string)$value);
			}

			if ($remove_rows)
			{
				$max = $rows ? max(array_keys($rows)) : 0;
				rsort($remove_rows);
				foreach ($remove_rows as $r)
				{
					if ($r !== $max || !isset($rows[$r]))
					{
						throw new \Exception('마지막 행만 뺄 수 있습니다.');
					}
					$sheet_data->removeChild($rows[$r]);
					unset($rows[$r]);
					$max = $rows ? max(array_keys($rows)) : 0;
				}
				$min_removed = min($remove_rows);

				// 빠진 행에 걸린 병합 정보 지우기
				$merge_parent = $doc->getElementsByTagNameNS(self::NS_MAIN, 'mergeCells')->item(0);
				if ($merge_parent)
				{
					foreach (iterator_to_array($merge_parent->childNodes) as $mc)
					{
						if ($mc instanceof \DOMElement && $mc->localName === 'mergeCell')
						{
							$parts = explode(':', $mc->getAttribute('ref'));
							[, $r2] = self::parseRef(end($parts));
							if ($r2 >= $min_removed)
							{
								$merge_parent->removeChild($mc);
							}
						}
					}
					$count = 0;
					foreach ($merge_parent->childNodes as $mc)
					{
						$count += ($mc instanceof \DOMElement) ? 1 : 0;
					}
					if ($count === 0)
					{
						$merge_parent->parentNode->removeChild($merge_parent);
					}
					else
					{
						$merge_parent->setAttribute('count', (string)$count);
					}
				}

				// 사용 범위(dimension) 줄이기, 커서가 빠진 행에 있으면 A1 로
				$dim = $doc->getElementsByTagNameNS(self::NS_MAIN, 'dimension')->item(0);
				if ($dim && strpos($dim->getAttribute('ref'), ':') !== false)
				{
					[$a, $b] = explode(':', $dim->getAttribute('ref'));
					[$bc] = self::parseRef($b);
					$dim->setAttribute('ref', $a . ':' . self::colLetter($bc) . max(1, $max));
				}
				foreach ($doc->getElementsByTagNameNS(self::NS_MAIN, 'selection') as $sel)
				{
					$sel->setAttribute('activeCell', 'A1');
					$sel->setAttribute('sqref', 'A1');
				}
			}

			$zip->addFromString($sheet_path, $doc->saveXML());
		}
		finally
		{
			$zip->close();
		}
	}

	/**
	 * 값이 들어간 범위만 보기 좋게 (양식 머리·안내문은 그대로)
	 *  - $from~$to 행, 1~$max_col 열: 얇은 테두리 · 한 줄 걸러 연한 줄무늬 · 맞춤 · 숫자는 천 단위 쉼표
	 *  - $kinds [열번호 => 'n'(숫자·오른쪽) | 'c'(가운데) | 'l'(왼쪽)]
	 *  - $total_row: 굵게 + 회색 바탕 (근로 합계 줄), 0 이면 없음
	 *  - 열 너비는 넣은 글자 길이만큼 넓힘 (좁히지는 않음) · "텍스트로 저장된 숫자" 초록 세모 숨김
	 *
	 * @throws \Exception
	 */
	public static function style(string $path, string $sheet_name, int $from, int $to, int $max_col, array $kinds, int $total_row = 0): void
	{
		if ($to < $from || $max_col < 1)
		{
			return;
		}
		$zip = new \ZipArchive();
		if ($zip->open($path) !== true)
		{
			throw new \Exception('결과 파일을 열 수 없습니다.');
		}
		try
		{
			$paths = self::sheetPaths($zip);
			if (!isset($paths[$sheet_name]))
			{
				return;
			}
			$sheet_path = $paths[$sheet_name];
			$st = self::_loadXml($zip->getFromName('xl/styles.xml'));
			$doc = self::_loadXml($zip->getFromName($sheet_path));
			$ns = self::NS_MAIN;
			$child = function (\DOMNode $parent, string $name) use ($ns) {
				foreach ($parent->childNodes as $c)
				{
					if ($c instanceof \DOMElement && $c->localName === $name)
					{
						return $c;
					}
				}
				return null;
			};
			$items = function (?\DOMElement $parent, string $name) {
				$out = [];
				if ($parent)
				{
					foreach ($parent->childNodes as $c)
					{
						if ($c instanceof \DOMElement && $c->localName === $name)
						{
							$out[] = $c;
						}
					}
				}
				return $out;
			};
			$root = $st->documentElement;
			$fonts = $child($root, 'fonts');
			$fills = $child($root, 'fills');
			$borders = $child($root, 'borders');
			$xfs = $child($root, 'cellXfs');
			if (!$fonts || !$fills || !$borders || !$xfs)
			{
				return;
			}
			$add = function (\DOMElement $parent, string $name, \DOMElement $el) use ($items) {
				$parent->appendChild($el);
				$n = count($items($parent, $name));
				$parent->setAttribute('count', (string)$n);
				return $n - 1;
			};
			$fill = function (string $rgb) use ($st, $ns, $fills, $add) {
				$f = $st->createElementNS($ns, 'fill');
				$pf = $st->createElementNS($ns, 'patternFill');
				$pf->setAttribute('patternType', 'solid');
				$fg = $st->createElementNS($ns, 'fgColor');
				$fg->setAttribute('rgb', $rgb);
				$bg = $st->createElementNS($ns, 'bgColor');
				$bg->setAttribute('indexed', '64');
				$pf->appendChild($fg);
				$pf->appendChild($bg);
				$f->appendChild($pf);
				return $add($fills, 'fill', $f);
			};
			$b = $st->createElementNS($ns, 'border');
			foreach (['left', 'right', 'top', 'bottom', 'diagonal'] as $side)
			{
				$e = $st->createElementNS($ns, $side);
				if ($side !== 'diagonal')
				{
					$e->setAttribute('style', 'thin');
					$c = $st->createElementNS($ns, 'color');
					$c->setAttribute('rgb', 'FFC9D1DC');
					$e->appendChild($c);
				}
				$b->appendChild($e);
			}
			$border_id = $add($borders, 'border', $b);
			$fill_stripe = $fill('FFF7F9FC');
			$fill_total = $fill('FFECEFF3');

			// 열마다 원래 서식(글꼴)을 바탕으로
			$sheet_root = $doc->documentElement;
			$cols_el = $child($sheet_root, 'cols');
			$col_style = [];
			$col_width = [];
			$col_attr = [];
			foreach ($items($cols_el, 'col') as $c)
			{
				for ($i = (int)$c->getAttribute('min'); $i <= (int)$c->getAttribute('max') && $i <= 16384; $i++)
				{
					$col_style[$i] = (int)$c->getAttribute('style');
					$col_width[$i] = (float)$c->getAttribute('width');
					$col_attr[$i] = $c;
				}
			}
			$xf_list = $items($xfs, 'xf');
			$font_list = $items($fonts, 'font');
			$bold_of = [];
			$cache = [];
			$xf_for = function (int $col, bool $stripe, bool $total) use (&$cache, &$bold_of, $col_style, $xf_list, $font_list, $kinds, $st, $ns, $xfs, $fonts, $add, $border_id, $fill_stripe, $fill_total) {
				$kind = $kinds[$col] ?? 'c';
				$base = $col_style[$col] ?? 0;
				$key = $base . '|' . $kind . '|' . ($stripe ? 1 : 0) . '|' . ($total ? 1 : 0);
				if (isset($cache[$key]))
				{
					return $cache[$key];
				}
				$src = $xf_list[$base] ?? $xf_list[0];
				$font_id = (int)$src->getAttribute('fontId');
				if ($total)
				{
					if (!isset($bold_of[$font_id]))
					{
						$f = isset($font_list[$font_id]) ? $font_list[$font_id]->cloneNode(true) : $st->createElementNS($ns, 'font');
						$bb = $st->createElementNS($ns, 'b');
						$bb->setAttribute('val', '1');
						$f->insertBefore($bb, $f->firstChild);
						$bold_of[$font_id] = $add($fonts, 'font', $f);
					}
					$font_id = $bold_of[$font_id];
				}
				$xf = $st->createElementNS($ns, 'xf');
				$xf->setAttribute('numFmtId', $kind === 'n' ? '3' : '49');
				$xf->setAttribute('fontId', (string)$font_id);
				$xf->setAttribute('fillId', (string)($total ? $fill_total : ($stripe ? $fill_stripe : 0)));
				$xf->setAttribute('borderId', (string)$border_id);
				$xf->setAttribute('xfId', '0');
				$xf->setAttribute('applyNumberFormat', '1');
				$xf->setAttribute('applyFont', '1');
				$xf->setAttribute('applyFill', '1');
				$xf->setAttribute('applyBorder', '1');
				$xf->setAttribute('applyAlignment', '1');
				$al = $st->createElementNS($ns, 'alignment');
				$al->setAttribute('horizontal', $kind === 'n' ? 'right' : ($kind === 'l' ? 'left' : 'center'));
				$al->setAttribute('vertical', 'center');
				$xf->appendChild($al);
				return $cache[$key] = $add($xfs, 'xf', $xf);
			};

			$sheet_data = $child($sheet_root, 'sheetData');
			$rows = [];
			foreach ($items($sheet_data, 'row') as $row)
			{
				$rows[(int)$row->getAttribute('r')] = $row;
			}
			$len = [];
			for ($r = $from; $r <= $to; $r++)
			{
				if (!isset($rows[$r]))
				{
					continue;
				}
				$stripe = (($r - $from) % 2) === 1;
				$total = $total_row > 0 && $r === $total_row;
				for ($c = 1; $c <= $max_col; $c++)
				{
					$cell = self::_cellOf($doc, $rows[$r], $c, $r);
					$cell->setAttribute('s', (string)$xf_for($c, $stripe, $total));
					$text = trim($cell->textContent);
					if ($text !== '')
					{
						if (($kinds[$c] ?? '') === 'n' && is_numeric($text))
						{
							$text = number_format((float)$text);
						}
						$w = 0;
						foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $ch)
						{
							$w += strlen($ch) > 1 ? 2 : 1;
						}
						$len[$c] = max($len[$c] ?? 0, $w);
					}
				}
			}

			// 열 너비: 글자 길이만큼 넓힘 (기존보다 좁히지 않음)
			if ($len)
			{
				if (!$cols_el)
				{
					$cols_el = $doc->createElementNS($ns, 'cols');
					$sheet_root->insertBefore($cols_el, $sheet_data);
				}
				$new = [];
				$last = max(array_merge(array_keys($col_attr), array_keys($len)));
				for ($i = 1; $i <= $last; $i++)
				{
					$el = $doc->createElementNS($ns, 'col');
					if (isset($col_attr[$i]))
					{
						foreach ($col_attr[$i]->attributes as $a)
						{
							$el->setAttribute($a->name, $a->value);
						}
					}
					$el->setAttribute('min', (string)$i);
					$el->setAttribute('max', (string)$i);
					$width = $col_width[$i] ?? 8.43;
					if (isset($len[$i]))
					{
						$width = max($width, min(60, $len[$i] * 1.15 + 2.5));
					}
					$el->setAttribute('width', (string)round($width, 2));
					$el->setAttribute('customWidth', '1');
					$new[] = $el;
				}
				while ($cols_el->firstChild)
				{
					$cols_el->removeChild($cols_el->firstChild);
				}
				foreach ($new as $el)
				{
					$cols_el->appendChild($el);
				}
			}

			// 초록 세모(텍스트로 저장된 숫자) 숨김 · 자리 순서를 지켜 넣음
			if (!$child($sheet_root, 'ignoredErrors'))
			{
				$ie = $doc->createElementNS($ns, 'ignoredErrors');
				$e = $doc->createElementNS($ns, 'ignoredError');
				$e->setAttribute('sqref', 'A' . $from . ':' . self::colLetter($max_col) . $to);
				$e->setAttribute('numberStoredAsText', '1');
				$ie->appendChild($e);
				$after = null;
				foreach ($sheet_root->childNodes as $c)
				{
					if ($c instanceof \DOMElement && in_array($c->localName, ['smartTags', 'drawing', 'legacyDrawing', 'legacyDrawingHF', 'drawingHF', 'picture', 'oleObjects', 'controls', 'webPublishItems', 'tableParts', 'extLst'], true))
					{
						$after = $c;
						break;
					}
				}
				$after ? $sheet_root->insertBefore($ie, $after) : $sheet_root->appendChild($ie);
			}

			$zip->addFromString('xl/styles.xml', $st->saveXML());
			$zip->addFromString($sheet_path, $doc->saveXML());
		}
		finally
		{
			$zip->close();
		}
	}

	/**
	 * 행 안에서 열 순서를 지켜 셀을 찾거나 (없으면 빈 셀) 만든다
	 */
	protected static function _cellOf(\DOMDocument $doc, \DOMElement $row, int $col, int $r): \DOMElement
	{
		$before = null;
		foreach ($row->childNodes as $c)
		{
			if (!($c instanceof \DOMElement) || $c->localName !== 'c')
			{
				continue;
			}
			[$cc] = self::parseRef($c->getAttribute('r'));
			if ($cc === $col)
			{
				return $c;
			}
			if ($cc > $col)
			{
				$before = $c;
				break;
			}
		}
		$cell = $doc->createElementNS(self::NS_MAIN, 'c');
		$cell->setAttribute('r', self::colLetter($col) . $r);
		$before ? $row->insertBefore($cell, $before) : $row->appendChild($cell);
		return $cell;
	}

	/**
	 * "BC12" => [55, 12]
	 */
	public static function parseRef(string $ref): array
	{
		if (!preg_match('/^\$?([A-Z]+)\$?([0-9]+)$/i', trim($ref), $m))
		{
			return [0, 0];
		}
		$col = 0;
		foreach (str_split(strtoupper($m[1])) as $ch)
		{
			$col = $col * 26 + (ord($ch) - 64);
		}
		return [$col, (int)$m[2]];
	}

	public static function colLetter(int $col): string
	{
		$s = '';
		while ($col > 0)
		{
			$mod = ($col - 1) % 26;
			$s = chr(65 + $mod) . $s;
			$col = intdiv($col - 1, 26);
		}
		return $s;
	}

	/**
	 * 행 안에서 열 순서를 지켜 셀을 찾거나 만들고, 문자열(inlineStr)로 값을 넣는다. 서식(s)은 유지.
	 */
	protected static function _setCell(\DOMDocument $doc, \DOMElement $row, int $col, int $r, $value): void
	{
		$ref = self::colLetter($col) . $r;
		$cell = null;
		$before = null;
		foreach ($row->childNodes as $c)
		{
			if (!($c instanceof \DOMElement) || $c->localName !== 'c')
			{
				continue;
			}
			[$cc] = self::parseRef($c->getAttribute('r'));
			if ($cc === $col)
			{
				$cell = $c;
				break;
			}
			if ($cc > $col)
			{
				$before = $c;
				break;
			}
		}
		if (!$cell)
		{
			$cell = $doc->createElementNS(self::NS_MAIN, 'c');
			$cell->setAttribute('r', $ref);
			$before ? $row->insertBefore($cell, $before) : $row->appendChild($cell);
		}
		while ($cell->firstChild)
		{
			$cell->removeChild($cell->firstChild);
		}
		if ($value === '')
		{
			$cell->removeAttribute('t');
			return;
		}
		// 숫자는 숫자 칸으로 (금액 합계가 엑셀에서 바로 되게)
		if (is_int($value) || is_float($value))
		{
			$cell->removeAttribute('t');
			$v = $doc->createElementNS(self::NS_MAIN, 'v');
			$v->appendChild($doc->createTextNode((string)$value));
			$cell->appendChild($v);
			return;
		}
		$cell->setAttribute('t', 'inlineStr');
		$is = $doc->createElementNS(self::NS_MAIN, 'is');
		$t = $doc->createElementNS(self::NS_MAIN, 't');
		$t->appendChild($doc->createTextNode($value));
		$is->appendChild($t);
		$cell->appendChild($is);
	}

	protected static function _parseSheet(string $xml, array $shared): array
	{
		$doc = self::_loadXml($xml);
		$rows = [];
		foreach ($doc->getElementsByTagNameNS(self::NS_MAIN, 'row') as $row)
		{
			$r = (int)$row->getAttribute('r');
			foreach ($row->childNodes as $cell)
			{
				if (!($cell instanceof \DOMElement) || $cell->localName !== 'c')
				{
					continue;
				}
				[$c, $cr] = self::parseRef($cell->getAttribute('r'));
				if ($r <= 0)
				{
					$r = $cr;
				}
				$type = $cell->getAttribute('t');
				$value = '';
				if ($type === 'inlineStr')
				{
					$is = $cell->getElementsByTagNameNS(self::NS_MAIN, 'is')->item(0);
					$value = $is ? self::_text($is) : '';
				}
				else
				{
					$v = $cell->getElementsByTagNameNS(self::NS_MAIN, 'v')->item(0);
					$value = $v ? $v->textContent : '';
					if ($type === 's')
					{
						$value = $shared[(int)$value] ?? '';
					}
				}
				$value = trim($value);
				if ($value !== '' && $c > 0)
				{
					$rows[$r][$c] = $value;
				}
			}
		}
		return $rows;
	}

	/**
	 * si / is 안의 t 글자 모두 (서식이 나뉜 r/t, 윗주 rPh 는 뺌)
	 */
	protected static function _text(\DOMElement $el): string
	{
		$text = '';
		foreach ($el->getElementsByTagNameNS(self::NS_MAIN, 't') as $t)
		{
			if ($t->parentNode && $t->parentNode->localName === 'rPh')
			{
				continue;
			}
			$text .= $t->textContent;
		}
		return $text;
	}

	protected static function _loadXml(string $xml): \DOMDocument
	{
		$doc = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		// 외부 엔티티는 읽지 않는다 (LIBXML_NONET, DTD 불러오기 없음)
		$ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		if (!$ok)
		{
			throw new \Exception('엑셀 파일 내용을 읽을 수 없습니다.');
		}
		return $doc;
	}

	/**
	 * 0.18.0 표 하나짜리 새 xlsx (저장 자료 › 한 파일로 받기). 숫자 칸은 숫자, 나머지는 글자
	 * @param array $head 머리 줄 글자들
	 * @param array $rows 줄들 (값 배열)
	 * @param array $num_cols 숫자로 쓸 열 번호(0부터)
	 */
	public static function writeSimple(string $dest, string $sheet_name, array $head, array $rows, array $num_cols = []): void
	{
		$grid = [1 => []];
		foreach (array_values($head) as $ci => $h)
		{
			$grid[1][$ci + 1] = (string)$h;
		}
		foreach (array_values($rows) as $ri => $row)
		{
			foreach (array_values($row) as $ci => $v)
			{
				$grid[$ri + 2][$ci + 1] = in_array($ci, $num_cols, true) && is_numeric($v) ? (int)$v : (string)$v;
			}
		}
		$widths = [];
		foreach (array_values($head) as $ci => $h)
		{
			$widths[$ci + 1] = in_array($ci, $num_cols, true) ? 14 : max(10, min(36, mb_strwidth((string)$h) + 6));
		}
		self::writeBook($dest, [$sheet_name => ['grid' => $grid, 'head' => [1], 'widths' => $widths, 'freeze' => 1]]);
	}

	/**
	 * 0.18.0 여러 탭 새 xlsx
	 * @param array $sheets [탭 이름 => ['grid' => [행(1부터) => [열(1부터) => 값]], 'head' => [굵게 쓸 행], 'widths' => [열 => 너비], 'freeze' => 고정할 행 수]]
	 *  - int 값은 숫자, 그 밖은 글자 (주민번호 앞자리 0 유지)
	 */
	public static function writeBook(string $dest, array $sheets): void
	{
		if (!class_exists('\\ZipArchive'))
		{
			throw new \Exception('서버에 ZipArchive 가 없어 엑셀을 만들 수 없습니다.');
		}
		$x = function ($v) { return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
		$zip = new \ZipArchive();
		if ($zip->open($dest, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true)
		{
			throw new \Exception('엑셀 파일을 만들지 못했습니다.');
		}
		$ct = '';
		$wb = '';
		$rels = '';
		$n = 0;
		foreach ($sheets as $name => $def)
		{
			$n++;
			$grid = $def['grid'] ?? [];
			ksort($grid);
			$head = array_flip($def['head'] ?? []);
			$data = '';
			foreach ($grid as $r => $row)
			{
				ksort($row);
				$data .= '<row r="' . (int)$r . '">';
				foreach ($row as $c => $v)
				{
					$ref = self::colLetter((int)$c) . (int)$r;
					if (is_int($v))
					{
						$data .= '<c r="' . $ref . '" s="2"><v>' . $v . '</v></c>';
					}
					elseif ((string)$v !== '')
					{
						$data .= '<c r="' . $ref . '" t="inlineStr"' . (isset($head[$r]) ? ' s="1"' : '') . '><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
					}
				}
				$data .= '</row>';
			}
			$cols = '';
			foreach ($def['widths'] ?? [] as $c => $w)
			{
				$cols .= '<col min="' . (int)$c . '" max="' . (int)$c . '" width="' . (int)$w . '" customWidth="1"/>';
			}
			$fr = (int)($def['freeze'] ?? 0);
			$sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="' . self::NS_MAIN . '">'
				. ($fr ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $fr . '" topLeftCell="A' . ($fr + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' : '')
				. ($cols !== '' ? '<cols>' . $cols . '</cols>' : '') . '<sheetData>' . $data . '</sheetData></worksheet>';
			$zip->addFromString('xl/worksheets/sheet' . $n . '.xml', $sheet);
			$ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
			$wb .= '<sheet name="' . $x(mb_substr((string)$name, 0, 31)) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
			$rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
		}
		$styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="' . self::NS_MAIN . '"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
			. '<fonts count="2"><font><sz val="11"/><name val="맑은 고딕"/></font><font><b/><sz val="11"/><name val="맑은 고딕"/></font></fonts>'
			. '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEEF1F6"/></patternFill></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>';
		$zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' . $ct . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
		$zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="' . self::NS_PKG_REL . '"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
		$zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="' . self::NS_MAIN . '" xmlns:r="' . self::NS_REL . '"><sheets>' . $wb . '</sheets></workbook>');
		$zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="' . self::NS_PKG_REL . '">' . $rels . '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
		$zip->addFromString('xl/styles.xml', $styles);
		$zip->close();
	}
}
