<?php

$lang->moonster_payroll = '급여 엑셀 변환';
$lang->moonster_payroll_title = '급여 엑셀 변환';
$lang->moonster_payroll_subtitle = 'taxntalk 급여 엑셀 → 위하고 T · SmartA 10 업로드 파일';

// 단계 안내
$lang->moonster_payroll_step1_desc = '지급월을 고르면 그 달 지급 블록 두 개(전달 귀속·그 달 귀속)의 수집 칸을 읽습니다.';
$lang->moonster_payroll_bulk_desc = 'taxntalk 엑셀 여러 개 → 파일마다 사업장 정하기 (파일명의 사업자번호·업체명으로 미리 고름) · 사업장당 1개';

$lang->moonster_payroll_ym_attr = '귀속월';
$lang->moonster_payroll_ym_pay = '지급월';
$lang->moonster_payroll_files = '급여 엑셀 (여러 개)';
$lang->moonster_payroll_ym_report = '신고월';
$lang->moonster_payroll_security = '급여·주민번호 자료라 모듈관리자만 볼 수 있음 · 올린 엑셀은 읽은 값만 DB에 저장하고 원본은 바로 삭제 (주민번호는 암호화)';

$lang->cmd_moonster_payroll_upload = '한꺼번에 올리기';

// 메시지
$lang->moonster_payroll_msg_not_permitted = '이 화면을 쓸 권한이 없습니다.';
$lang->moonster_payroll_msg_login_required = '로그인이 필요합니다.';
$lang->moonster_payroll_msg_no_zip = '서버에 PHP zip·dom 확장이 없어 엑셀을 다룰 수 없습니다. 호스팅 설정에서 켜 주세요.';
$lang->moonster_payroll_msg_month_required = '귀속월을 골라 주세요.';
$lang->moonster_payroll_msg_file_required = '파일을 골라 주세요.';
$lang->moonster_payroll_msg_too_many = '한 번에 %d개까지 올릴 수 있습니다.';
$lang->moonster_payroll_msg_no_valid_file = '올릴 수 있는 파일이 없습니다.';
$lang->moonster_payroll_msg_uploaded = '%s → %s 에 저장했습니다.';
$lang->moonster_payroll_msg_pending = '파일 %d개를 받았습니다. 아래에서 파일마다 넣을 사업장을 확인하고 [이대로 저장]를 눌러 주세요.';
$lang->moonster_payroll_msg_assigned = '파일 %d개를 읽어 DB에 저장했습니다 (원본은 지움).';
$lang->moonster_payroll_msg_removed = '%s 자료를 지웠습니다.';
$lang->moonster_payroll_msg_config_saved = '설정을 저장했습니다.';
$lang->moonster_payroll_msg_lockout = '저장하면 지금 계정이 이 화면을 못 쓰게 됩니다. 내 그룹을 하나 이상 골라 주세요.';
