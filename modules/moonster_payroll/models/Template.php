<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 설정 › 기본에서 바꿔 올린 양식 (소득구분마다 xlsx 1개, 영구 보관 · 자동 삭제 안 함)
 * 올린 것이 없으면 모듈에 들어 있는 빈 양식(tpl/*.xlsx)을 씀 (Export::templatePath)
 *   files/moonster_payroll/templates/{wage|biz|daily|etc}.xlsx + templates.json
 *   (상위 폴더에 웹 접근 막음 .htaccess 가 있음. 작업 정리(cleanup)는 m* 폴더만 지움)
 */
class Template
{
	public const TYPES = ['wage' => '근로소득', 'biz' => '사업소득', 'daily' => '일용소득', 'etc' => '기타소득'];

	public static function dir(): string
	{
		Job::protectRoot();
		$dir = Job::root() . 'templates/';
		if (!is_dir($dir))
		{
			@mkdir($dir, 0755, true);
		}
		return $dir;
	}

	public static function path(string $type): string
	{
		return self::dir() . $type . '.xlsx';
	}

	protected static function _meta(): array
	{
		$f = self::dir() . 'templates.json';
		$data = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
		return is_array($data) ? $data : [];
	}

	protected static function _saveMeta(array $meta): void
	{
		file_put_contents(self::dir() . 'templates.json', json_encode($meta, JSON_UNESCAPED_UNICODE), LOCK_EX);
	}

	/**
	 * [type => ['label','filename','uploaded','size'|null]]
	 */
	public static function all(): array
	{
		$meta = self::_meta();
		$list = [];
		foreach (self::TYPES as $type => $label)
		{
			$m = (isset($meta[$type]) && is_file(self::path($type))) ? $meta[$type] : null;
			$list[$type] = ['type' => $type, 'label' => $label, 'file' => $m];
		}
		return $list;
	}

	public static function save(string $type, array $file): void
	{
		if (!isset(self::TYPES[$type]))
		{
			throw new \Exception('알 수 없는 양식 종류');
		}
		if ($why = Job::checkUpload($file))
		{
			throw new \Exception(self::TYPES[$type] . ' 양식 : ' . $why);
		}
		if (!move_uploaded_file($file['tmp_name'], self::path($type)))
		{
			throw new \Exception(self::TYPES[$type] . ' 양식 : 저장 실패');
		}
		$meta = self::_meta();
		$meta[$type] = ['filename' => basename((string)$file['name']), 'uploaded' => time(), 'size' => (int)$file['size']];
		self::_saveMeta($meta);
	}

	public static function delete(string $type): void
	{
		if (!isset(self::TYPES[$type]))
		{
			return;
		}
		@unlink(self::path($type));
		$meta = self::_meta();
		unset($meta[$type]);
		self::_saveMeta($meta);
	}
}
