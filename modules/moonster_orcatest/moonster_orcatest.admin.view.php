<?php
class moonster_orcatestAdminView extends moonster_orcatest
{
    public function dispMoonster_orcatestAdminContent()
    {
        $member = Context::get('logged_info');
        if (($member->is_admin ?? '') !== 'Y') {
            return $this->makeObject(-1, 'msg_not_permitted');
        }
        $this->setLayoutPath($this->module_path . 'tpl/');
        $this->setLayoutFile('site_layout');
        $result = $_SESSION['moonster_orcatest_result'] ?? '';
        unset($_SESSION['moonster_orcatest_result']);
        Context::set('orca_success', strpos($result, '연결 성공') === 0);
        Context::set('orca_result', htmlspecialchars($result, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $this->setTemplatePath($this->module_path . 'tpl/');
        $this->setTemplateFile('index');
    }
}
