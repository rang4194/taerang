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
}
