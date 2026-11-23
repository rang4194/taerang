<?php

namespace Rhymix\Modules\Moonster_Payroll\Controllers;

use ModuleObject;
use Rhymix\Modules\Moonster_Payroll\Models\Db;
use Rhymix\Modules\Moonster_Payroll\Models\Job;

/**
 * 급여 엑셀 변환 모듈 공통
 *
 * 쓰는 사람: 이 페이지의 '관리' 권한(사이트 메뉴 편집 → 권한)이 있는 회원 + 최고관리자만.
 * 원본 엑셀은 웹 접근이 막힌 폴더에 잠깐만 두고 (models/Job.php), 읽은 값은 DB 에 남긴다 (models/Db.php, 주민번호는 암호화).
 */
class Base extends ModuleObject
{
	public function moduleInstall()
	{
		Job::protectRoot();
		Db::createTables();
		return new \BaseObject();
	}

	public function checkUpdate()
	{
		return !Job::isProtected() || !Db::tablesReady();
	}

	public function moduleUpdate()
	{
		Job::protectRoot();
		Db::createTables();
		return new \BaseObject(0, 'success_updated');
	}

	/**
	 * 관리자 판정: 최고관리자 또는 설정 › 권한의 관리자 그룹 (시트 마감 표시, 구글 계정 연결 현황, 설정)
	 */
	public static function isAdminUser(): bool
	{
		$logged_info = \Context::get('logged_info');
		if (!$logged_info || !$logged_info->member_srl)
		{
			return false;
		}
		if ($logged_info->is_admin === 'Y')
		{
			return true;
		}
		$mine = (array)($logged_info->group_list ?? []);
		foreach (\Rhymix\Modules\Moonster_Payroll\Models\Config::get()->admin_groups as $g)
		{
			if (isset($mine[$g]))
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * 매니저 판정 (이 모듈 설정이 사이트 메뉴·모듈 권한보다 우선)
	 *  - 최고관리자: 항상
	 *  - 매니저 그룹을 골라 두었으면: 그 그룹 회원만 (페이지 '관리'·'접근' 권한과 상관없음)
	 *  - 매니저 그룹이 비어 있으면: 페이지 '관리' 권한자 (처음 설정용)
	 */
	public static function isManagerUser(int $module_srl): bool
	{
		return self::managerReason($module_srl) !== '';
	}

	/**
	 * 매니저인 근거 ('' = 매니저 아님): admin / group:그룹명 / grant
	 */
	public static function managerReason(int $module_srl, ?array $groups = null): string
	{
		$logged_info = \Context::get('logged_info');
		if (!$logged_info || !$logged_info->member_srl)
		{
			return '';
		}
		if ($logged_info->is_admin === 'Y')
		{
			return 'admin';
		}
		$groups = $groups ?? \Rhymix\Modules\Moonster_Payroll\Models\Config::get()->manager_groups;
		if ($groups)
		{
			$mine = (array)($logged_info->group_list ?? []);
			foreach ($groups as $g)
			{
				if (isset($mine[$g]))
				{
					return 'group:' . \Context::replaceUserLang((string)$mine[$g]);
				}
			}
			return '';
		}
		if (!$module_srl)
		{
			return '';
		}
		$module_info = \ModuleModel::getModuleInfoByModuleSrl($module_srl);
		if (!$module_info)
		{
			return '';
		}
		$grant = \ModuleModel::getGrant($module_info, $logged_info);
		return !empty($grant->manager) ? 'grant' : '';
	}

	protected function getSkinPath(): string
	{
		$skin = trim((string)($this->module_info->skin ?? ''), '/');
		if ($skin === '' || $skin === 'USE_DEFAULT' || !preg_match('/^[a-z0-9_]+$/i', $skin) || !is_dir($this->module_path . 'skins/' . $skin))
		{
			$skin = 'default';
		}
		return $this->module_path . 'skins/' . $skin . '/';
	}
}
