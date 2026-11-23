<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

use Rhymix\Framework\DB as RxDB;
use Rhymix\Framework\Security;

/**
 * 읽은 값 DB 보관 (원본 엑셀은 보관 시간이 지나면 지워져도 값은 남음)
 *  - moonster_payroll_file   : 회원 × 사업장 × 귀속월 1줄 (같은 셋이면 새 값으로 바꿈)
 *  - moonster_payroll_person : 사람마다 1줄 (근로·사업·기타·일용), 항목별 금액은 items(JSON)
 *  - 주민번호는 사이트 키로 암호화해 저장 (rrn_enc), 꺼낼 때 rrn() 으로 풂
 */
class Db
{
	public const TABLES = ['moonster_payroll_file', 'moonster_payroll_person'];

	public static function tablesReady(): bool
	{
		$db = RxDB::getInstance();
		foreach (self::TABLES as $t)
		{
			if (!$db->isTableExists($t))
			{
				return false;
			}
		}
		return $db->isColumnExists('moonster_payroll_file', 'meta');
	}

	public static function createTables(): void
	{
		$db = RxDB::getInstance();
		foreach (self::TABLES as $t)
		{
			if (!$db->isTableExists($t))
			{
				$db->createTable(\RX_BASEDIR . 'modules/moonster_payroll/schemas/' . $t . '.xml');
			}
		}
		if (!$db->isColumnExists('moonster_payroll_file', 'meta'))
		{
			$db->addColumn('moonster_payroll_file', 'meta', 'bigtext');
		}
	}

	public static function getFile(int $member_srl, string $bizno, string $attr): ?object
	{
		$out = executeQuery('moonster_payroll.getPayrollFile', ['member_srl' => $member_srl, 'bizno' => $bizno, 'attr_ym' => $attr]);
		return ($out->toBool() && $out->data) ? (is_array($out->data) ? reset($out->data) : $out->data) : null;
	}

	/**
	 * 파일 하나 저장 (같은 회원·사업장·귀속월이 있으면 지우고 새로)
	 */
	public static function saveFile(int $member_srl, string $bizno, string $attr, string $company, string $filename, array $analysis): int
	{
		if (!self::tablesReady())
		{
			throw new \Exception('DB 표가 없습니다. 관리자 페이지에서 이 모듈 [업데이트]를 눌러 주세요.');
		}
		$db = RxDB::getInstance();
		$db->beginTransaction();
		try
		{
			self::deleteFile($member_srl, $bizno, $attr);
			$file_srl = (int)getNextSequence();
			$people = 0;
			$pay = $ded = $net = 0;
			$counts = [];
			foreach ($analysis['tabs'] ?? [] as $type => $tab)
			{
				$counts[] = $type . ':' . (int)$tab['count'];
				foreach ($tab['people'] ?? [] as $p)
				{
					$rrn = preg_replace('/[^0-9]/', '', (string)($p['rrn_full'] ?? ''));
					// 사람 한 줄 그대로 (주민번호는 따로 암호화 칸에)
					$items = $p;
					unset($items['rrn_full'], $items['rrn']);
					$out = executeQuery('moonster_payroll.insertPayrollPerson', [
						'person_srl' => getNextSequence(),
						'file_srl' => $file_srl,
						'income_type' => (string)$type,
						'row_no' => (int)($p['row'] ?? 0),
						'emp_code' => (string)($p['code'] ?? ''),
						'name' => (string)($p['name'] ?? ''),
						'rrn_enc' => $rrn !== '' ? Security::encrypt($rrn) : '',
						'rrn_mask' => (string)($p['rrn'] ?? ''),
						'dept' => (string)($p['dept'] ?? ''),
						'rank' => (string)($p['rank'] ?? ''),
						'pay' => (int)($p['pay'] ?? 0),
						'ded' => (int)($p['ded'] ?? 0),
						'net' => (int)($p['net'] ?? 0),
						'tax' => (int)($p['tax'] ?? 0),
						'attr_raw' => (string)($p['attr'] ?? ''),
						'paid_raw' => (string)($p['paid'] ?? ''),
						'items' => json_encode($items, JSON_UNESCAPED_UNICODE),
					]);
					if (!$out->toBool())
					{
						throw new \Exception('DB 저장 실패: ' . $out->getMessage());
					}
					$people++;
					$pay += (int)($p['pay'] ?? 0);
					$ded += (int)($p['ded'] ?? 0);
					$net += (int)($p['net'] ?? 0);
				}
			}
			$out = executeQuery('moonster_payroll.insertPayrollFile', [
				'file_srl' => $file_srl,
				'member_srl' => $member_srl,
				'bizno' => $bizno,
				'attr_ym' => $attr,
				'company' => mb_substr($company, 0, 200),
				'filename' => mb_substr($filename, 0, 250),
				'tab_counts' => implode(',', $counts),
				'meta' => json_encode(self::_meta($analysis), JSON_UNESCAPED_UNICODE),
				'people' => $people,
				'pay_total' => $pay,
				'ded_total' => $ded,
				'net_total' => $net,
				'regdate' => date('YmdHis'),
			]);
			if (!$out->toBool())
			{
				throw new \Exception('DB 저장 실패: ' . $out->getMessage());
			}
			$db->commit();
			return $file_srl;
		}
		catch (\Throwable $e)
		{
			$db->rollback();
			throw $e instanceof \Exception ? $e : new \Exception($e->getMessage());
		}
	}

	/**
	 * 분석 결과에서 사람 목록만 뺀 것 (탭 이름·머리글·경고 등)
	 */
	protected static function _meta(array $analysis): array
	{
		foreach ($analysis['tabs'] ?? [] as $k => $tab)
		{
			$analysis['tabs'][$k]['people'] = [];
		}
		return $analysis;
	}

	/**
	 * 귀속월 목록: [사업자번호 => ['filename','company','uploaded']]
	 */
	public static function listFiles(int $member_srl, string $attr): array
	{
		if (!self::tablesReady())
		{
			return [];
		}
		$out = executeQueryArray('moonster_payroll.getPayrollFilesByAttr', ['member_srl' => $member_srl, 'attr_ym' => $attr]);
		$list = [];
		foreach ($out->toBool() ? ($out->data ?: []) : [] as $f)
		{
			$list[(string)$f->bizno] = ['filename' => (string)$f->filename, 'company' => (string)$f->company, 'uploaded' => strtotime((string)$f->regdate) ?: 0];
		}
		return $list;
	}

	/**
	 * DB 값으로 분석 결과 다시 만들기 (원본 엑셀 없이)
	 *  - 지급월 점검은 신고월마다 달라서 여기서 $pay 로 다시 함
	 *  - 주민번호는 풀어서 rrn_full 에 (화면용)
	 */
	public static function analysis(int $member_srl, string $bizno, string $attr, string $pay): ?array
	{
		$f = self::getFile($member_srl, $bizno, $attr);
		if (!$f)
		{
			return null;
		}
		$a = json_decode((string)$f->meta, true);
		if (!is_array($a))
		{
			return null;
		}
		$out = executeQueryArray('moonster_payroll.getPayrollPersons', ['file_srl' => $f->file_srl]);
		foreach ($out->toBool() ? ($out->data ?: []) : [] as $row)
		{
			$p = json_decode((string)$row->items, true) ?: [];
			$p['rrn'] = (string)$row->rrn_mask;
			$p['rrn_full'] = self::rrn((string)$row->rrn_enc);
			$type = (string)$row->income_type;
			if (!isset($a['tabs'][$type]))
			{
				continue;
			}
			$a['tabs'][$type]['people'][] = $p;
		}
		// 지급월 점검 다시
		foreach ($a['tabs'] as $type => &$tab)
		{
			if ($type === 'wage')
			{
				continue;
			}
			$bad = 0;
			foreach ($tab['people'] as &$p)
			{
				$p['flags'] = array_values(array_filter($p['flags'] ?? [], function ($fl) { return strpos($fl['text'], '지급월 다름') !== 0; }));
				if (($p['paid'] ?? '') !== '' && !Analyzer::sameMonth((string)$p['paid'], $pay))
				{
					$p['flags'][] = ['level' => 'warn', 'text' => '지급월 다름 (' . $p['paid'] . ')'];
					$bad++;
				}
			}
			unset($p);
			$tab['warnings'] = array_values(array_filter($tab['warnings'] ?? [], function ($w) { return strpos($w['text'], '지급월이 고른 달과 다름') !== 0; }));
			if ($bad)
			{
				$tab['warnings'][] = ['level' => 'warn', 'text' => "지급월이 고른 달과 다름 {$bad}명", 'scope' => 'people'];
			}
		}
		unset($tab);
		return $a;
	}

	/**
	 * 귀속월 옮기기 (옮길 귀속월에 같은 사업장이 있으면 그것을 지움)
	 */
	public static function moveFile(int $member_srl, string $bizno, string $from, string $to): void
	{
		$f = self::getFile($member_srl, $bizno, $from);
		if (!$f)
		{
			throw new \Exception('저장된 자료를 찾지 못했습니다.');
		}
		self::deleteFile($member_srl, $bizno, $to);
		$out = executeQuery('moonster_payroll.updatePayrollFileAttr', ['file_srl' => $f->file_srl, 'attr_ym' => $to, 'regdate' => date('YmdHis')]);
		if (!$out->toBool())
		{
			throw new \Exception('귀속월을 바꾸지 못했습니다: ' . $out->getMessage());
		}
	}

	public static function deleteFile(int $member_srl, string $bizno, string $attr): void
	{
		if (!self::tablesReady())
		{
			return;
		}
		$f = self::getFile($member_srl, $bizno, $attr);
		if ($f)
		{
			executeQuery('moonster_payroll.deletePayrollPersons', ['file_srl' => $f->file_srl]);
			executeQuery('moonster_payroll.deletePayrollFile', ['file_srl' => $f->file_srl]);
		}
	}

	/**
	 * 암호화된 주민번호 풀기 (이 사이트 키로 잠근 것만 풀림)
	 */
	public static function rrn(string $enc): string
	{
		return $enc !== '' ? (string)Security::decrypt($enc) : '';
	}
}
