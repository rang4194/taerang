<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 구글 시트(비공개)에서 신고 대상 사업장 읽기 — Sheets API + 서비스 계정 (composer 없이 openssl JWT)
 *
 * 시트 구조 (탭 '2026'):
 *  - 3~5행 다단 머리글(병합), 6행 필터행, 7행부터 자료
 *  - 앞쪽 고정 열: 순서, 사업자등록번호, 사업자명, 대표명, 고객상태 …
 *  - 월 블록 반복: 'N월귀속 M월지급' 아래 수집·원천·간이지급 / 중퇴·사업·일용·기타 (6·12월은 '근로' 추가)
 *    → 열 번호를 고정하지 않고 머리글 글자로 블록과 열을 찾는다
 * 규칙 (사용자 확정 2026-11-21):
 *  - 사업자등록번호 빈 행 제외
 *  - 블록 '수집' 칸에 글자가 있으면 그 블록 신고 의무 있음
 *  - N월 신고 = (N-1월귀속 N-1월지급) + (N-2월귀속 N-1월지급)
 * 시트는 읽기만 한다 (scope spreadsheets.readonly).
 */
class Sheet
{
	public const SCOPE = 'https://www.googleapis.com/auth/spreadsheets.readonly';
	public const CACHE_SECONDS = 600;

	/**
	 * 수집 값이 이 글자를 담고 있으면 '확인' 배지 (목록에는 남김)
	 */
	public const SPECIAL_WORDS = ['해지', '취소', '중도퇴사', '퇴사', '급여없음', '없음', '휴업', '폐업'];

	protected $config;

	/**
	 * @param object $config sheet_id, sheet_tab, key_path
	 */
	public function __construct(object $config)
	{
		$this->config = $config;
	}

	public static function cacheDir(): string
	{
		return Job::root() . 'cache/';
	}

	/**
	 * 신고월(YYYYMM) 대상 사업장 목록
	 *
	 * @return array ['rows' => [...], 'blocks' => [...], 'fetched' => time, 'total' => 사업자번호 있는 행 수]
	 * @throws \Exception
	 */
	public function reportTargets(string $ym_report, bool $refresh = false, bool $allow_stale = false): array
	{
		$y = (int)substr($ym_report, 0, 4);
		$n = (int)substr($ym_report, 4, 2);
		$pay = self::shiftMonth($y, $n, -1);
		$attr2 = self::shiftMonth($y, $n, -2);
		$this->config->sheet_tab_resolved = Config::tabFor($this->config, sprintf('%04d%02d', $pay[0], $pay[1]));

		$data = $this->values($refresh, $allow_stale);
		$values = $data['values'];
		$wanted = [
			['attr' => $pay, 'pay' => $pay],
			['attr' => $attr2, 'pay' => $pay],
		];

		$head = $this->_header($values);
		$blocks = [];
		foreach ($wanted as $w)
		{
			$block = $this->_findBlock($head, $w['attr'], $w['pay']);
			$block['attr'] = sprintf('%04d%02d', $w['attr'][0], $w['attr'][1]);
			$block['pay'] = sprintf('%04d%02d', $w['pay'][0], $w['pay'][1]);
			$block['label'] = $w['attr'][1] . '월귀속 ' . $w['pay'][1] . '월지급';
			$blocks[] = $block;
		}
		if (!array_filter($blocks, function ($b) { return $b['found']; }))
		{
			throw new \Exception('시트에서 ' . $blocks[0]['label'] . ' / ' . $blocks[1]['label'] . ' 블록을 찾지 못했습니다. 탭 이름과 머리글을 확인해 주세요.');
		}

		$c_bizno = $this->_fixedCol($head, ['사업자등록번호', '사업자번호']);
		$c_name = $this->_fixedCol($head, ['사업자명', '상호', '업체명']);
		$c_ceo = $this->_fixedCol($head, ['대표명', '대표자', '대표']);
		$c_state = $this->_fixedCol($head, ['고객상태', '상태']);
		$c_no = $this->_fixedCol($head, ['순서', '번호']);
		if ($c_bizno < 0)
		{
			throw new \Exception("시트에서 '사업자등록번호' 열을 찾지 못했습니다.");
		}

		$rows = [];
		$total = 0;
		foreach ($values as $i => $row)
		{
			if ($i < $head['data_start'])
			{
				continue;
			}
			$bizno = preg_replace('/[^0-9]/', '', (string)($row[$c_bizno] ?? ''));
			if ($bizno === '')
			{
				continue;
			}
			$total++;
			$item = [
				'sheet_row' => $i + 1,
				'no' => $c_no >= 0 ? trim((string)($row[$c_no] ?? '')) : '',
				'bizno' => $bizno,
				'company' => $c_name >= 0 ? trim((string)($row[$c_name] ?? '')) : '',
				'ceo' => $c_ceo >= 0 ? trim((string)($row[$c_ceo] ?? '')) : '',
				'state' => $c_state >= 0 ? trim((string)($row[$c_state] ?? '')) : '',
				'blocks' => [],
				'special' => false,
			];
			foreach ($blocks as $bi => $block)
			{
				if (!$block['found'])
				{
					continue;
				}
				$collect = trim((string)($row[$block['cols']['수집']] ?? ''));
				if ($collect === '')
				{
					continue;
				}
				$kinds = [];
				foreach ($block['cols'] as $label => $c)
				{
					if ($label === '수집')
					{
						continue;
					}
					$v = trim((string)($row[$c] ?? ''));
					if ($v !== '' && $v !== '0' && $v !== '-')
					{
						$kinds[$label] = $v;
					}
				}
				$special = self::isSpecial($collect);
				$item['special'] = $item['special'] || $special;
				$item['blocks'][$bi] = [
					'attr' => $block['attr'],
					'pay' => $block['pay'],
					'label' => $block['label'],
					'collect' => $collect,
					'special' => $special,
					'kinds' => $kinds,
				];
			}
			if ($item['blocks'])
			{
				$rows[] = $item;
			}
		}

		return ['rows' => $rows, 'blocks' => $blocks, 'fetched' => $data['fetched'], 'total' => $total, 'hash' => $data['hash'] ?? '', 'stale' => !empty($data['stale'])];
	}

	/**
	 * 지급월 → 두 귀속월 [전달 귀속, 그 달 귀속] (YYYYMM)
	 */
	public static function attrsForPay(string $ym_pay): array
	{
		$y = (int)substr($ym_pay, 0, 4);
		$m = (int)substr($ym_pay, 4, 2);
		$prev = self::shiftMonth($y, $m, -1);
		return [sprintf('%04d%02d', $prev[0], $prev[1]), $ym_pay];
	}

	/**
	 * 지급월(YYYYMM) 기준 사업장 목록 (사업장 현황·업로드·상세 공용)
	 *  - 블록 두 개: (전달 귀속, 이 달 지급) / (이 달 귀속, 이 달 지급)
	 *  - 당/익월(G) 이 당월이면 이 달 귀속, 익월이면 전달 귀속이 기본 귀속월. 다른 블록에도 글자가 있으면 같이 보여 줌
	 *  - 두 블록 수집 칸이 모두 비면 목록에서 뺌 (hidden 으로 셈)
	 *  - N월 메모 = 이 지급월 블록 오른쪽 '메모' 칸, 신고팀 메모 = 업체메모(S)
	 *
	 * @return array ['rows','attrs','labels','fetched','hash','stale','hidden','total','tab']
	 * @throws \Exception
	 */
	public function payTargets(string $ym_pay, bool $refresh = false, bool $allow_stale = false): array
	{
		$y = (int)substr($ym_pay, 0, 4);
		$m = (int)substr($ym_pay, 4, 2);
		[$a_prev, $a_cur] = self::attrsForPay($ym_pay);
		$this->config->sheet_tab_resolved = Config::tabFor($this->config, $ym_pay);
		$data = $this->values($refresh, $allow_stale);
		$values = $data['values'];
		$head = $this->_header($values);

		$want = [
			$a_prev => [[(int)substr($a_prev, 0, 4), (int)substr($a_prev, 4)], [$y, $m]],
			$a_cur => [[$y, $m], [$y, $m]],
		];
		$blocks = [];
		foreach ($want as $attr => [$at, $pt])
		{
			$b = $this->_findBlock($head, $at, $pt);
			$b['start'] = $this->_blockStart($head, $at, $pt);
			$b['label'] = $at[1] . '월귀속 ' . $pt[1] . '월지급';
			$blocks[$attr] = $b;
		}
		if (!$blocks[$a_prev]['found'] && !$blocks[$a_cur]['found'])
		{
			throw new \Exception('시트(탭 ' . $this->config->sheet_tab_resolved . ')에서 ' . $blocks[$a_prev]['label'] . ' / ' . $blocks[$a_cur]['label'] . ' 블록을 찾지 못했습니다.');
		}
		// 이 지급월 메모 칸: 이 달 귀속 블록 시작 오른쪽에서 처음 나오는 '메모'
		$c_mmemo = -1;
		$c_pass = -1;
		$start = max($blocks[$a_cur]['start'], $blocks[$a_prev]['start']);
		if ($start >= 0)
		{
			$br = -1;
			foreach ($head['rows'] as $r => $cells)
			{
				if (mb_strpos((string)($cells[$start] ?? ''), '귀속') !== false)
				{
					$br = $r;
					break;
				}
			}
			for ($c = $start + 1; $br >= 0 && $c < $head['width']; $c++)
			{
				$bn = (string)($head['rows'][$br][$c] ?? '');
				if (mb_strpos($bn, '귀속') !== false && !preg_match('/(^|[^0-9])' . $m . '월지급$/u', $bn))
				{
					break; // 다음 지급월 블록
				}
				$v = '';
				foreach ($head['order'] as $r)
				{
					$x = (string)($head['rows'][$r][$c] ?? '');
					if ($r >= $br && $x !== '' && mb_strpos($x, '귀속') === false)
					{
						$v = $x;
					}
				}
				if ($v === '전달' && $c_pass < 0)
				{
					$c_pass = $c;
				}
				if ($v === '메모')
				{
					$c_mmemo = $c;
					break;
				}
			}
		}

		$c_bizno = $this->_fixedCol($head, ['사업자등록번호', '사업자번호']);
		$c_plain = $this->_fixedColAfter($head, ['사업자번호'], $c_bizno);
		$c_name = $this->_fixedCol($head, ['사업자명', '상호', '업체명']);
		$c_ceo = $this->_fixedCol($head, ['대표명', '대표자', '대표']);
		$c_state = $this->_fixedCol($head, ['고객상태']);
		$c_ob = $this->_fixedCol($head, ['원천의무']);
		$c_when = $this->_fixedCol($head, ['당/익월', '당익월']);
		$c_memo_n = $this->_fixedCol($head, ['업체메모(N)']);
		$c_memo_s = $this->_fixedCol($head, ['업체메모(S)', '업체메모']);
		if ($c_bizno < 0)
		{
			throw new \Exception("시트에서 '사업자등록번호' 열을 찾지 못했습니다.");
		}
		$get = function (array $row, int $c): string { return $c >= 0 ? trim((string)($row[$c] ?? '')) : ''; };

		$rows = [];
		$hidden = 0;
		$total = 0;
		foreach ($values as $i => $row)
		{
			if ($i < $head['data_start'])
			{
				continue;
			}
			$bizno = preg_replace('/[^0-9]/', '', $get($row, $c_bizno));
			if ($bizno === '')
			{
				$bizno = preg_replace('/[^0-9]/', '', $get($row, $c_plain));
			}
			if ($bizno === '')
			{
				continue;
			}
			$total++;
			$when = $get($row, $c_when);
			$item = [
				'sheet_row' => $i + 1,
				'bizno' => $bizno,
				'company' => $get($row, $c_name),
				'ceo' => $get($row, $c_ceo),
				'state' => $get($row, $c_state),
				'ob' => $get($row, $c_ob),
				'when' => $when === '익월' ? '익월' : '당월',
				'base_attr' => $when === '익월' ? $a_prev : $a_cur,
				'memo_n' => $get($row, $c_memo_n),
				'memo_s' => $get($row, $c_memo_s),
				'mmemo' => $get($row, $c_mmemo),
				'pass' => $get($row, $c_pass),
				'cells' => [],
			];
			foreach ($blocks as $attr => $b)
			{
				if (!$b['found'])
				{
					continue;
				}
				$collect = $get($row, $b['cols']['수집']);
				if ($collect === '')
				{
					continue;
				}
				$kinds = [];
				foreach ($b['cols'] as $label => $c)
				{
					$v = $label === '수집' ? '' : $get($row, $c);
					if ($v !== '' && $v !== '0' && $v !== '-')
					{
						$kinds[$label] = $v;
					}
				}
				$item['cells'][$attr] = ['attr' => $attr, 'word' => $collect, 'col' => Xlsx::colLetter($b['cols']['수집'] + 1), 'kinds' => $kinds];
			}
			if (!$item['cells'])
			{
				$hidden++;
				continue;
			}
			ksort($item['cells']);
			$rows[] = $item;
		}
		return [
			'rows' => $rows, 'attrs' => [$a_prev, $a_cur],
			'labels' => [$a_prev => $blocks[$a_prev]['label'], $a_cur => $blocks[$a_cur]['label']],
			'found' => [$a_prev => $blocks[$a_prev]['found'], $a_cur => $blocks[$a_cur]['found']],
			'mmemo_found' => $c_mmemo >= 0,
			'fetched' => $data['fetched'], 'hash' => $data['hash'] ?? '', 'stale' => !empty($data['stale']),
			'hidden' => $hidden, 'total' => $total, 'tab' => $this->config->sheet_tab_resolved,
		];
	}

	/**
	 * 블록 이름 칸(병합 첫 칸)의 열 번호, 없으면 -1
	 */
	protected function _blockStart(array $head, array $attr, array $pay): int
	{
		$name = $attr[1] . '월귀속' . $pay[1] . '월지급';
		foreach ($head['rows'] as $cells)
		{
			foreach ($cells as $c => $v)
			{
				if ($v === $name || preg_match('/^(' . $attr[0] . '년?)?' . $attr[1] . '월귀속(' . $pay[0] . '년?)?' . $pay[1] . '월지급$/u', $v))
				{
					return $c;
				}
			}
		}
		return -1;
	}

	/**
	 * 같은 이름 칸이 여럿일 때 $after 열 다음에 나오는 것 (사업자등록번호 뒤 '사업자번호' = 하이픈 없는 번호)
	 */
	protected function _fixedColAfter(array $head, array $names, int $after): int
	{
		foreach ($head['rows'] as $cells)
		{
			foreach ($cells as $c => $v)
			{
				if ($c > $after && in_array($v, $names, true))
				{
					return $c;
				}
			}
		}
		return -1;
	}

	/**
	 * 한 칸 쓰기 (회원 본인 구글 계정 액세스 토큰으로)
	 * @throws \Exception
	 */
	public static function writeCell(string $sheet_id, string $tab, string $a1, string $value, string $token): void
	{
		$range = "'" . str_replace("'", "''", $tab) . "'!" . $a1;
		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($sheet_id) . '/values/' . rawurlencode($range) . '?valueInputOption=RAW';
		$res = self::_http('PUT', $url, json_encode(['range' => $range, 'majorDimension' => 'ROWS', 'values' => [[$value]]], JSON_UNESCAPED_UNICODE), ['Authorization: Bearer ' . $token, 'Content-Type: application/json']);
		if ($res['status'] !== 200)
		{
			$msg = json_decode($res['body'], true)['error']['message'] ?? ('HTTP ' . $res['status']);
			throw new \Exception('시트에 쓰지 못했습니다: ' . $msg . ($res['status'] === 403 ? ' (연결한 구글 계정에 이 시트 편집 권한이 있는지 확인)' : ''));
		}
	}

	/**
	 * 한 칸 읽기 (서비스 계정, 캐시 없이)
	 * @throws \Exception
	 */
	public function readCell(string $tab, string $a1): string
	{
		$token = $this->_accessToken();
		$range = "'" . str_replace("'", "''", $tab) . "'!" . $a1;
		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode((string)$this->config->sheet_id) . '/values/' . rawurlencode($range) . '?valueRenderOption=FORMATTED_VALUE';
		$res = self::_http('GET', $url, null, ['Authorization: Bearer ' . $token]);
		if ($res['status'] !== 200)
		{
			throw new \Exception('시트 칸을 읽지 못했습니다 (HTTP ' . $res['status'] . ')');
		}
		return trim((string)(json_decode($res['body'], true)['values'][0][0] ?? ''));
	}

	/**
	 * 시트 보관본 지우기 (마감 표시 뒤 새로 읽게)
	 */
	public static function clearCache(): void
	{
		foreach (glob(self::cacheDir() . 'sheet_*.json') ?: [] as $f)
		{
			@unlink($f);
		}
	}

	/**
	 * 신고월 → 두 블록 [귀속, 지급] (시트 없이도 업로드 화면에 씀)
	 */
	public static function blocksFor(string $ym_report): array
	{
		$y = (int)substr($ym_report, 0, 4);
		$n = (int)substr($ym_report, 4, 2);
		$pay = self::shiftMonth($y, $n, -1);
		$attr2 = self::shiftMonth($y, $n, -2);
		$p = sprintf('%04d%02d', $pay[0], $pay[1]);
		return [
			['attr' => $p, 'pay' => $p, 'label' => $pay[1] . '월귀속 ' . $pay[1] . '월지급'],
			['attr' => sprintf('%04d%02d', $attr2[0], $attr2[1]), 'pay' => $p, 'label' => $attr2[1] . '월귀속 ' . $pay[1] . '월지급'],
		];
	}

	public static function isSpecial(string $collect): bool
	{
		foreach (self::SPECIAL_WORDS as $w)
		{
			if (mb_strpos($collect, $w) !== false)
			{
				return true;
			}
		}
		return false;
	}

	public static function shiftMonth(int $y, int $m, int $delta): array
	{
		$t = $y * 12 + ($m - 1) + $delta;
		return [intdiv($t, 12), $t % 12 + 1];
	}

	/**
	 * 머리글 정리: 병합 셀은 API 가 첫 칸에만 값을 주므로 오른쪽으로 채워 넣는다
	 */
	protected function _header(array $values): array
	{
		// 데이터 시작 = '필터행' 글자가 있는 행 다음 (못 찾으면 7행). 그 위 행은 모두 머리글
		$filter_row = 5;
		for ($r = 0; $r < min(12, count($values)); $r++)
		{
			foreach ($values[$r] ?? [] as $v)
			{
				if (self::norm((string)$v) === '필터행')
				{
					$filter_row = $r;
					break 2;
				}
			}
		}
		$head_rows = range(0, $filter_row - 1);
		$data_start = $filter_row + 1;

		$filled = [];
		$width = 0;
		foreach ($head_rows as $r)
		{
			$width = max($width, count($values[$r] ?? []));
		}
		foreach ($head_rows as $r)
		{
			$last = '';
			for ($c = 0; $c < $width; $c++)
			{
				$v = self::norm((string)($values[$r][$c] ?? ''));
				// 블록 이름 줄(귀속·지급)만 오른쪽으로 채움
				if ($v !== '')
				{
					$last = $v;
				}
				$filled[$r][$c] = $v !== '' ? $v : (mb_strpos($last, '귀속') !== false ? $last : '');
			}
		}
		return ['rows' => $filled, 'order' => $head_rows, 'width' => $width, 'data_start' => $data_start];
	}

	public static function norm(string $s): string
	{
		return preg_replace('/\s+/u', '', $s);
	}

	/**
	 * 'N월귀속M월지급' 블록 찾기 → 수집·원천·간이지급·중퇴·사업·일용·기타·근로 열
	 */
	protected function _findBlock(array $head, array $attr, array $pay): array
	{
		$name = $attr[1] . '월귀속' . $pay[1] . '월지급';
		$cols = [];
		$found = false;
		foreach ($head['rows'] as $r => $cells)
		{
			foreach ($cells as $c => $v)
			{
				if ($v !== $name && !preg_match('/^(' . $attr[0] . '년?)?' . $attr[1] . '월귀속(' . $pay[0] . '년?)?' . $pay[1] . '월지급$/u', $v))
				{
					continue;
				}
				$found = true;
				// 이 열의 아래 머리글 줄에서 항목 이름
				// 이 열의 아래 머리글 줄 중 가장 아래 글자가 항목 이름 (예: 수집 / 중퇴·사업·일용·기타·근로)
				$label = '';
				foreach ($head['order'] as $r2)
				{
					$v2 = $r2 > $r ? ($head['rows'][$r2][$c] ?? '') : '';
					if ($v2 !== '' && mb_strpos($v2, '귀속') === false)
					{
						$label = $v2;
					}
				}
				if ($label !== '' && !isset($cols[$label]))
				{
					$cols[$label] = $c;
				}
			}
			if ($found)
			{
				break;
			}
		}
		// '수집' 은 꼭 있어야 함
		$collect = null;
		foreach ($cols as $label => $c)
		{
			if (mb_strpos($label, '수집') !== false)
			{
				$collect = $c;
				unset($cols[$label]);
				break;
			}
		}
		if ($collect === null)
		{
			return ['found' => false, 'cols' => []];
		}
		return ['found' => true, 'cols' => ['수집' => $collect] + $cols];
	}

	protected function _fixedCol(array $head, array $names): int
	{
		foreach ($names as $n)
		{
			foreach ($head['rows'] as $cells)
			{
				foreach ($cells as $c => $v)
				{
					if ($v === $n)
					{
						return $c;
					}
				}
			}
		}
		return -1;
	}

	/**
	 * 탭 전체 값 (10분 캐시)
	 *
	 * @throws \Exception
	 */
	/** 오래된 보관본이라도 먼저 보여 줄 수 있는 최대 시간(초). 그 안이면 화면은 바로, 새로 읽기는 뒤에서 */
	public const STALE_SECONDS = 86400;

	public function values(bool $refresh = false, bool $allow_stale = false): array
	{
		$sheet_id = trim((string)($this->config->sheet_id ?? ''));
		$tab = trim((string)($this->config->sheet_tab_resolved ?? $this->config->sheet_tab ?? ''));
		if ($sheet_id === '' || $tab === '')
		{
			throw new \Exception('관리자 설정에서 구글 시트 ID와 탭 이름을 넣어 주세요.');
		}
		$cache = self::cacheDir() . 'sheet_' . substr(sha1($sheet_id . '|' . $tab), 0, 16) . '.json';
		$age = is_file($cache) ? time() - filemtime($cache) : PHP_INT_MAX;
		if (!$refresh && ($age < self::CACHE_SECONDS || ($allow_stale && $age < self::STALE_SECONDS)))
		{
			$data = json_decode((string)file_get_contents($cache), true);
			if (is_array($data) && isset($data['values']))
			{
				$data['hash'] = $data['hash'] ?? sha1(json_encode($data['values'], JSON_UNESCAPED_UNICODE));
				$data['stale'] = $age >= self::CACHE_SECONDS;
				return $data;
			}
		}

		$token = $this->_accessToken();
		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($sheet_id) . '/values/' . rawurlencode($tab) . '?majorDimension=ROWS&valueRenderOption=FORMATTED_VALUE';
		$res = self::_http('GET', $url, null, ['Authorization: Bearer ' . $token]);
		if ($res['status'] !== 200)
		{
			$msg = json_decode($res['body'], true)['error']['message'] ?? ('HTTP ' . $res['status']);
			throw new \Exception('구글 시트(탭 ' . $tab . ')를 읽지 못했습니다: ' . $msg . ($res['status'] === 403 ? ' (서비스 계정에 시트 공유가 되어 있는지 확인)' : ''));
		}
		$json = json_decode($res['body'], true);
		$data = ['values' => $json['values'] ?? [], 'fetched' => time()];
		$data['hash'] = sha1(json_encode($data['values'], JSON_UNESCAPED_UNICODE));
		if (!is_dir(self::cacheDir()))
		{
			@mkdir(self::cacheDir(), 0755, true);
		}
		@file_put_contents($cache, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
		$data['stale'] = false;
		return $data;
	}

	/**
	 * 서비스 계정 JWT → 액세스 토큰 (50분 캐시)
	 */
	protected function _accessToken(): string
	{
		$key = Config::keyData($this->config);

		$cache = self::cacheDir() . 'token_' . substr(sha1($key['client_email'] . ($key['private_key_id'] ?? '')), 0, 16) . '.json';
		if (is_file($cache))
		{
			$t = json_decode((string)file_get_contents($cache), true);
			if (!empty($t['token']) && ($t['expires'] ?? 0) > time() + 60)
			{
				return $t['token'];
			}
		}

		if (!function_exists('openssl_sign'))
		{
			throw new \Exception('서버에 PHP openssl 확장이 없어 구글 인증을 할 수 없습니다.');
		}
		$now = time();
		$b64 = function ($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); };
		$header = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
		$claims = $b64(json_encode([
			'iss' => $key['client_email'],
			'scope' => self::SCOPE,
			'aud' => $key['token_uri'] ?? 'https://oauth2.googleapis.com/token',
			'iat' => $now,
			'exp' => $now + 3600,
		]));
		$signature = '';
		if (!openssl_sign($header . '.' . $claims, $signature, $key['private_key'], OPENSSL_ALGO_SHA256))
		{
			throw new \Exception('서비스 계정 키로 서명하지 못했습니다.');
		}
		$jwt = $header . '.' . $claims . '.' . $b64($signature);

		$res = self::_http('POST', $key['token_uri'] ?? 'https://oauth2.googleapis.com/token', http_build_query([
			'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
			'assertion' => $jwt,
		]), ['Content-Type: application/x-www-form-urlencoded']);
		$json = json_decode($res['body'], true);
		if ($res['status'] !== 200 || empty($json['access_token']))
		{
			throw new \Exception('구글 인증 실패: ' . ($json['error_description'] ?? $json['error'] ?? ('HTTP ' . $res['status'])));
		}
		if (!is_dir(self::cacheDir()))
		{
			@mkdir(self::cacheDir(), 0755, true);
		}
		@file_put_contents($cache, json_encode(['token' => $json['access_token'], 'expires' => $now + (int)($json['expires_in'] ?? 3600) - 600]), LOCK_EX);
		return $json['access_token'];
	}

	/**
	 * 인증서 묶음 경로: php.ini(curl.cainfo·openssl.cafile) → 라이믹스 composer/ca-bundle. 없으면 '' (curl 기본값)
	 */
	public static function caBundle(): string
	{
		foreach (['curl.cainfo', 'openssl.cafile'] as $ini)
		{
			$v = (string)ini_get($ini);
			if ($v !== '' && is_readable($v))
			{
				return '';
			}
		}
		$path = \RX_BASEDIR . 'common/vendor/composer/ca-bundle/res/cacert.pem';
		return is_readable($path) ? $path : '';
	}

	public static function _http(string $method, string $url, ?string $body, array $headers): array
	{
		if (!function_exists('curl_init'))
		{
			throw new \Exception('서버에 PHP curl 확장이 없습니다.');
		}
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_CONNECTTIMEOUT => 8,
			// 시트 값(JSON 1MB 남짓)을 gzip 으로 받아 시간 줄임
			CURLOPT_ENCODING => '',
		]);
		// 윈도 PHP 처럼 php.ini 에 인증서 묶음이 없으면 라이믹스에 들어 있는 것을 씀 (검증은 그대로 켬)
		$ca = self::caBundle();
		if ($ca !== '')
		{
			curl_setopt($ch, CURLOPT_CAINFO, $ca);
		}
		if ($body !== null)
		{
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}
		$resp = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err = curl_error($ch);
		curl_close($ch);
		if ($resp === false)
		{
			throw new \Exception('구글 서버에 연결하지 못했습니다: ' . $err);
		}
		return ['status' => $status, 'body' => (string)$resp];
	}
}
