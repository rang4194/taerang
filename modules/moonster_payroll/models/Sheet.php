<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 구글 시트(비공개)에서 사업장 목록 읽기 — Sheets API, 누른 회원 본인 구글 계정(OAuth)으로 (0.17.1~ 서비스 계정 없음)
 *
 * 보관본 (files/moonster_payroll/cache/sheet_*.json):
 *  - 화면은 늘 보관본만 씀. 시트는 [시트 업데이트하기]를 누를 때만 읽음 (작업 중 화면이 바뀌지 않게)
 *  - 읽은 새 값은 먼저 *.pending.json 에 두고, 회원이 고른 사업장만 보관본에 반영 (SheetSync)
 *  - 뒤에서 10분마다 바뀜 확인만 (pending 공용, 10분 안이면 다시 안 읽음)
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
 * 시트에 쓰는 것은 관리자 마감 표시 한 칸뿐 (writeCell).
 */
class Sheet
{
	/** 뒤에서 바뀜 확인할 때 새로 읽은 값(pending)을 다시 쓰는 시간(초) */
	public const PENDING_SECONDS = 600;

	/**
	 * 수집 값이 이 글자를 담고 있으면 '확인' 배지 (목록에는 남김)
	 */
	public const SPECIAL_WORDS = ['해지', '취소', '중도퇴사', '퇴사', '급여없음', '없음', '휴업', '폐업'];

	protected $config;

	/** @var string 시트를 읽을 회원 구글 액세스 토큰 (새로 읽을 때만) */
	protected $token = '';

	/** @var array|null 보관본 대신 쓸 값 (바뀜 비교용) */
	protected $preset = null;

	/**
	 * @param object $config sheet_id, sheet_tab
	 */
	public function __construct(object $config)
	{
		$this->config = $config;
	}

	public function withToken(string $token): self
	{
		$this->token = $token;
		return $this;
	}

	public function useData(?array $data): self
	{
		$this->preset = $data;
		return $this;
	}

	/**
	 * 지급월에 맞는 탭으로 정하기
	 */
	public function forPay(string $ym_pay): self
	{
		$this->config->sheet_tab_resolved = Config::tabFor($this->config, $ym_pay);
		return $this;
	}

	public function tab(): string
	{
		return trim((string)($this->config->sheet_tab_resolved ?? $this->config->sheet_tab ?? ''));
	}

	public static function cacheDir(): string
	{
		return Job::root() . 'cache/';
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
		$this->forPay($ym_pay);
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
			'fetched' => (int)($data['fetched'] ?? 0), 'hash' => $data['hash'] ?? '', 'stale' => false, 'meta' => $data['meta'] ?? [],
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
	 * 한 칸 읽기 (회원 구글 토큰, 보관본 없이)
	 * @throws \Exception
	 */
	public static function readCell(string $sheet_id, string $tab, string $a1, string $token): string
	{
		$range = "'" . str_replace("'", "''", $tab) . "'!" . $a1;
		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($sheet_id) . '/values/' . rawurlencode($range) . '?valueRenderOption=FORMATTED_VALUE';
		$res = self::_http('GET', $url, null, ['Authorization: Bearer ' . $token]);
		if ($res['status'] !== 200)
		{
			throw new \Exception('시트 칸을 읽지 못했습니다 (HTTP ' . $res['status'] . ')');
		}
		return trim((string)(json_decode($res['body'], true)['values'][0][0] ?? ''));
	}

	/**
	 * 보관본 한 칸만 고치기 (마감 표시 뒤, 시트 전체를 다시 읽지 않고). 새로 읽어 둔 pending 에도 같이
	 */
	public function patchCell(int $sheet_row, string $col, string $value): void
	{
		$c = self::colIndex($col);
		foreach ([$this->cacheFile(), $this->pendingFile()] as $file)
		{
			$data = self::_read($file);
			if (!$data)
			{
				continue;
			}
			$r = $sheet_row - 1;
			if (!isset($data['values'][$r]))
			{
				continue;
			}
			$row = $data['values'][$r];
			for ($i = count($row); $i < $c; $i++)
			{
				$row[$i] = '';
			}
			$row[$c] = $value;
			$data['values'][$r] = $row;
			$data['hash'] = self::hashOf($data['values']);
			self::_write($file, $data);
		}
	}

	/**
	 * 열 글자(A, AB) → 0부터 세는 번호
	 */
	public static function colIndex(string $col): int
	{
		$n = 0;
		foreach (str_split(strtoupper($col)) as $ch)
		{
			$n = $n * 26 + (ord($ch) - 64);
		}
		return $n - 1;
	}

	/**
	 * 시트 보관본 지우기 (설정에서 시트 주소를 바꿨을 때)
	 */
	public static function clearCache(): void
	{
		foreach (glob(self::cacheDir() . 'sheet_*.json') ?: [] as $f)
		{
			@unlink($f);
		}
		foreach (glob(self::cacheDir() . 'token_*.json') ?: [] as $f)
		{
			@unlink($f); // 예전 서비스 계정 토큰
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
	 * 탭 전체 값
	 *  - $refresh = false : 보관본 (몇 시간이 지났어도 그대로). 없으면 코드 404 예외 (아직 안 불러옴)
	 *  - $refresh = true  : 회원 토큰으로 시트를 새로 읽음 (보관본에 저장하지 않음 → SheetSync 가 정함)
	 *
	 * @return array ['values','fetched','hash','meta'?]
	 * @throws \Exception
	 */
	public function values(bool $refresh = false, bool $allow_stale = false): array
	{
		if ($this->preset !== null)
		{
			return $this->preset;
		}
		if (trim((string)($this->config->sheet_id ?? '')) === '' || $this->tab() === '')
		{
			throw new \Exception('설정 › 구글 시트에서 시트 주소와 탭 이름을 넣어 주세요.');
		}
		if (!$refresh)
		{
			$data = self::_read($this->cacheFile());
			if (!$data)
			{
				throw new \Exception('아직 시트를 불러오지 않았어요.', 404);
			}
			return $data;
		}
		return $this->fetch();
	}

	/**
	 * 회원 토큰으로 시트 탭 전체 읽기
	 * @throws \Exception
	 */
	public function fetch(): array
	{
		if ($this->token === '')
		{
			throw new \Exception('먼저 내 구글 계정을 연결해 주세요.', 401);
		}
		$sheet_id = trim((string)$this->config->sheet_id);
		$tab = $this->tab();
		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($sheet_id) . '/values/' . rawurlencode($tab) . '?majorDimension=ROWS&valueRenderOption=FORMATTED_VALUE';
		$res = self::_http('GET', $url, null, ['Authorization: Bearer ' . $this->token]);
		if ($res['status'] !== 200)
		{
			$msg = json_decode($res['body'], true)['error']['message'] ?? ('HTTP ' . $res['status']);
			throw new \Exception('구글 시트(탭 ' . $tab . ')를 읽지 못했습니다: ' . $msg . (in_array($res['status'], [403, 404], true) ? ' (연결한 구글 계정이 이 시트를 볼 수 있는지 확인)' : ''));
		}
		$values = json_decode($res['body'], true)['values'] ?? [];
		return ['values' => $values, 'fetched' => time(), 'hash' => self::hashOf($values)];
	}

	public static function hashOf(array $values): string
	{
		return sha1(json_encode($values, JSON_UNESCAPED_UNICODE));
	}

	public function cacheFile(): string
	{
		return self::cacheDir() . 'sheet_' . substr(sha1(trim((string)$this->config->sheet_id) . '|' . $this->tab()), 0, 16) . '.json';
	}

	public function pendingFile(): string
	{
		return substr($this->cacheFile(), 0, -5) . '.pending.json';
	}

	public function cache(): ?array
	{
		return self::_read($this->cacheFile());
	}

	public function pending(): ?array
	{
		return self::_read($this->pendingFile());
	}

	/**
	 * 보관본 저장 (meta: saved, by_member, by_nick, applied …)
	 */
	public function saveCache(array $values, int $fetched, array $meta): array
	{
		$data = ['values' => $values, 'fetched' => $fetched, 'hash' => self::hashOf($values), 'meta' => $meta + ['saved' => time()]];
		self::_write($this->cacheFile(), $data);
		return $data;
	}

	public function savePending(array $data, int $member_srl): void
	{
		$data['by_member'] = $member_srl;
		self::_write($this->pendingFile(), $data);
	}

	public function dropPending(): void
	{
		@unlink($this->pendingFile());
	}

	protected static function _read(string $file): ?array
	{
		if (!is_file($file))
		{
			return null;
		}
		$data = json_decode((string)file_get_contents($file), true);
		if (!is_array($data) || !isset($data['values']) || !is_array($data['values']))
		{
			return null;
		}
		$data['hash'] = $data['hash'] ?? self::hashOf($data['values']);
		$data['fetched'] = (int)($data['fetched'] ?? filemtime($file));
		$data['meta'] = $data['meta'] ?? [];
		return $data;
	}

	protected static function _write(string $file, array $data): void
	{
		if (!is_dir(self::cacheDir()))
		{
			@mkdir(self::cacheDir(), 0755, true);
		}
		if (@file_put_contents($file . '.tmp', json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX) !== false)
		{
			@rename($file . '.tmp', $file);
		}
	}

	/**
	 * 사업자번호 → 값 줄 번호(0부터) (머리글 아래 자료 줄만)
	 */
	public function rowsByBizno(array $values): array
	{
		$head = $this->_header($values);
		$c_bizno = $this->_fixedCol($head, ['사업자등록번호', '사업자번호']);
		$c_plain = $this->_fixedColAfter($head, ['사업자번호'], $c_bizno);
		$out = [];
		foreach ($values as $i => $row)
		{
			if ($i < $head['data_start'])
			{
				continue;
			}
			$b = preg_replace('/[^0-9]/', '', trim((string)($row[$c_bizno] ?? '')));
			if ($b === '' && $c_plain >= 0)
			{
				$b = preg_replace('/[^0-9]/', '', trim((string)($row[$c_plain] ?? '')));
			}
			if ($b !== '' && !isset($out[$b]))
			{
				$out[$b] = $i;
			}
		}
		return ['rows' => $out, 'data_start' => $head['data_start']];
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
