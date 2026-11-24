<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 회원별 화면 기억 (DB 표 없이 files/moonster_payroll/prefs/m{회원번호}.json)
 *  - detail_form : 상세 화면 양식 'card'(기존 양식) / 'table'(팀스 양식)
 *  - upload_open : 업로드 화면 "귀속월별 업로드 현황" 펼침 Y/N
 *  - pending_open : 업로드 화면 "사업장 정하기" 펼침 Y/N
 *  - upload_mode : 업로드 화면 자료 넣는 방법 'teams'(팀스 가져오기) / 'excel'(엑셀 업로드)
 */
class Prefs
{
	public const KEYS = [
		'detail_form' => ['card', 'table'],
		'upload_open' => ['N', 'Y'],
		'pending_open' => ['Y', 'N'],
		'upload_mode' => ['teams', 'excel'],
	];

	protected static function _file(int $member_srl): string
	{
		return Job::root() . 'prefs/m' . $member_srl . '.json';
	}

	public static function get(int $member_srl): array
	{
		$out = [];
		foreach (self::KEYS as $k => $allowed)
		{
			$out[$k] = $allowed[0];
		}
		$file = self::_file($member_srl);
		if ($member_srl && is_file($file))
		{
			$saved = json_decode((string)file_get_contents($file), true) ?: [];
			foreach (self::KEYS as $k => $allowed)
			{
				if (isset($saved[$k]) && in_array($saved[$k], $allowed, true))
				{
					$out[$k] = $saved[$k];
				}
			}
		}
		return $out;
	}

	public static function set(int $member_srl, string $key, string $value): bool
	{
		if (!$member_srl || !isset(self::KEYS[$key]) || !in_array($value, self::KEYS[$key], true))
		{
			return false;
		}
		$prefs = self::get($member_srl);
		$prefs[$key] = $value;
		Job::protectRoot();
		$dir = dirname(self::_file($member_srl));
		if (!is_dir($dir))
		{
			@mkdir($dir, 0755, true);
		}
		return @file_put_contents(self::_file($member_srl), json_encode($prefs), LOCK_EX) !== false;
	}
}
