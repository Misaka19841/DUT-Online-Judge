<?php

// this class depends on getUOJConf from uoj-judger-lib.php sometimes
// be sure to include the lib
// TODO: move getUOJConf into a static class independent of uoj-judger-lib.php

class UOJProblem {
    use UOJDataTrait;
	use UOJArticleTrait;

    protected ?UOJProblemCandidateDataManager $candidate_data_manager = null;

    // The signed number is public within a bank. The positive primary key stays internal.
    public static function parseNumber($number): ?int {
        if (!is_string($number) || !preg_match('/\A([Gg]?)([1-9][0-9]{0,8})\z/', $number, $m)) {
            return null;
        }
        return $m[1] === '' ? (int)$m[2] : -(int)$m[2];
    }

    public static function formatNumber(int $number): string {
        return $number < 0 ? 'G'.(-$number) : (string)$number;
    }

    public function publicNumber(): string {
        return self::formatNumber($this->info['bank_no']);
    }

    public static function resolveNumber($number): ?string {
        $value = self::parseNumber($number);
        if ($value === null) {
            return null;
        }
        $id = DB::selectSingle([
            "select id from problems", "where", ['bank_no' => $value]
        ]);
        return $id === false ? null : (string)$id;
    }

    public static function lastNumber(bool $gpu): int {
        $number = DB::selectSingle($gpu
            ? "select coalesce(-min(bank_no), 0) from problems where bank_no < 0"
            : "select coalesce(max(bank_no), 0) from problems where bank_no > 0");
        if ($number === false) {
            throw new RuntimeException('读取题库编号失败，请检查 problems 表的 bank_no 字段。');
        }
        return (int)$number;
    }

    public static function withNumberLock(callable $action) {
        // Serialize allocation and tail rollback on the same DB connection.
        if (!DB::selectSingle("select get_lock('doj_problem_number', 10)")) {
            throw new RuntimeException('题号分配繁忙，请稍后再试。');
        }
        try {
            return $action();
        } finally {
            DB::selectSingle("select release_lock('doj_problem_number')");
        }
    }

    public static function createInBank(array $info, bool $gpu, string $statement = '', string $markdown = ''): self {
        $id = self::withNumberLock(function() use ($info, $gpu, $statement, $markdown) {
            $next = self::lastNumber($gpu) + 1;
            if ($next > 999999999) {
                throw new RuntimeException('题号超出范围。');
            }
            $info['bank_no'] = $gpu ? -$next : $next;
            $info['assigned_to_judger'] = $gpu ? 'gpu' : 'any';
            if (!DB::startTransaction()) {
                throw new RuntimeException('创建题目事务启动失败。');
            }
            try {
                if (!DB::insert([
                    "insert into problems", DB::bracketed_fields(array_keys($info)),
                    "values", DB::tuple(array_values($info))
                ])) {
                    throw new RuntimeException('创建题目失败。');
                }
                $info['id'] = (string)DB::insert_id();
                if (!DB::insert([
                    "insert into problems_contents", "(id, statement, statement_md)",
                    "values", DB::tuple([$info['id'], $statement, $markdown])
                ])) {
                    throw new RuntimeException('保存题面失败。');
                }
                if (!DB::commit()) {
                    throw new RuntimeException('创建题目事务提交失败。');
                }
            } catch (Throwable $e) {
                DB::rollback();
                throw $e;
            }
            return $info['id'];
        });
        svnNewProblem($id);
        $problem = self::query($id);
        if (!$problem) {
            throw new RuntimeException('读取新题失败。');
        }
        return $problem;
    }

    public static function query($id) {
        if (!isset($id) || !validateUInt($id)) {
            return null;
        }
        $info = DB::selectFirst([
		    "select * from problems",
		    "where", ['id' => $id]
        ]);
        if (!$info) {
            return null;
        }
        return new UOJProblem($info);
    }

    public static function upgradeToContestProblem() {
        return (new UOJContestProblem(self::cur()->info, UOJContest::cur()))->setAsCur()->valid();
    }

    public static function userCanManageSomeProblem(array $user = null) {
        if (!$user) {
            return false;
        }
        return DB::selectFirst([
            DB::lc(), "select 1 from problems_permissions",
            "where", [
                'username' => $user['username']
            ], DB::limit(1)
        ]) != null;
    }

    public function __construct($info) {
        $this->info = $info;
    }

    public function getTitle(array $cfg = []) {
        $cfg += [
            'with' => 'id',
            'simplify' => false
        ];
        $title = $this->info['title'];
        if ($cfg['simplify']) {
            $title = trim($title);
            $title = mb_ereg_replace('^(\[[^\]]*\]|【[^】]*】)', '', $title);
            $title = trim($title);
        }
        if ($cfg['with'] == 'id') {
            return "#{$this->publicNumber()}. {$title}";
        } else {
            return $title;
        }
    }

    public function getUri($where = '') {
	    return "/problem/{$this->publicNumber()}{$where}";
    }

    public function getLink(array $cfg = []) {
        return HTML::link($this->getUri(), $this->getTitle($cfg));
    }

    public function getAttachmentUri() {
        return '/download/problem/'.$this->publicNumber().'/attachment.zip';
    }

    public function getMainDataUri() {
        return '/download/problem/'.$this->publicNumber().'/main.zip';
    }

    public function findInContests() {
        $res = DB::selectAll([
            "select contest_id from contests_problems",
            "where", ['problem_id' => $this->info['id']]
        ]);
        $cps = [];
        foreach ($res as $row) {
            $cp = new UOJContestProblem($this->info, UOJContest::query($row['contest_id']));
            if ($cp->valid()) {
                $cps[] = $cp;
            }
        }
        return $cps;
    }

    public function userCanClickZan(array $user = null) {
        if ($this->userCanView($user)) {
            return true;
        }
        foreach ($this->findInContests() as $cp) {
            if ($cp->userCanClickZan($user)) {
                return true;
            }
        }
        return false;
    }
    
    public function getZanBlock() {
        return ClickZans::getBlock('P', $this->info['id'], $this->info['zan']);
    }

    public function usesGpu(): bool {
        return ($this->info['assigned_to_judger'] ?? '') === 'gpu';
    }

    public function getSubmissionRequirement() {
        if ($this->usesGpu()) {
            return [['name' => 'answer', 'type' => 'source code', 'file_name' => 'answer.code',
                'languages' => ['C++17', 'Python3']]];
        }
        return json_decode($this->info['submission_requirement'], true);
    }
    public function getExtraConfig($key = null) {
        $extra_config = json_decode($this->info['extra_config'], true);
        mergeConfig($extra_config, [
            'view_content_type' => 'ALL',
            'view_all_details_type' => 'ALL',
            'view_details_type' => 'ALL',
            'need_to_review_hack' => false,
            'add_hack_as' => 'ex_test',
            'presentation_mode' => 'normal'
        ]);
        
        return $key === null ? $extra_config : $extra_config[$key];
    }
    public function getCustomTestRequirement() {
        $extra_config = json_decode($this->info['extra_config'], true);
        if (!$this->usesGpu() && isset($extra_config['custom_test_requirement'])) {
            return $extra_config['custom_test_requirement'];
        } else {
            $answer = [
                'name' => 'answer',
                'type' => 'source code',
                'file_name' => 'answer.code'
            ];
            foreach ($this->getSubmissionRequirement() as $req) {
                if ($req['name'] == 'answer' && $req['type'] == 'source code' && isset($req['languages'])) {
                    $answer['languages'] = $req['languages'];
                }
            }
            return [
                $answer, [
                    'name' => 'input',
                    'type' => 'text',
                    'file_name' => 'input.txt'
                ]
            ];
        }
    }

    public function userCanView(array $user = null, array $cfg = []) {
        $cfg += ['ensure' => false];
        if ($this->info['is_hidden'] && !$this->userCanManage($user)) {
            $cfg['ensure'] && UOJResponse::page404();
            return false;
        }
        return true;
    }

    /**
     * Get a SQL cause to determine whether a user can view a problem
     * Need to be consistent with the member function userCanView
     */
    public static function sqlForUserCanView(array $user = null) {
        if (isSuperUser($user)) {
            return "(1)";
        } elseif (UOJProblem::userCanManageSomeProblem($user)) {
            return DB::lor([
                "problems.is_hidden" => false,
                DB::land([
                    "problems.is_hidden" => true, [
                        "problems.id", "in", DB::rawbracket([
                            "select problem_id from problems_permissions",
                            "where", ["username" => $user['username']]
                        ])
                    ]
                ])
            ]);
        } else {
            return "(problems.is_hidden = false)";
        }
    }

    public function userCanUploadSubmissionViaZip(array $user = null) {
	    foreach ($this->getSubmissionRequirement() as $req) {
		    if ($req['type'] == 'source code') {
                return false;
            }
        }
        return true;
    }

    public function userCanDownloadAttachments(array $user = null) {
        if ($this->userCanView($user)) {
            return true;
        }
        foreach ($this->findInContests() as $cp) {
            if ($cp->userCanDownloadAttachments($user)) {
                return true;
            }
        }
        return false;
    }

    public function userCanManage(array $user = null) {
        if (!$user) {
            return false;
        }
        if (isSuperUser($user)) {
            return true;
        }
        return DB::selectFirst([
            DB::lc(), "select 1 from problems_permissions",
            "where", [
                'username' => $user['username'],
                'problem_id' => $this->info['id']
            ]
        ]) != null;
    }

    public function preHackCheck(array $user = null) {
        return $this->info['hackable'] && (!$user || $this->userCanView($user));
    }

    public function needToReviewHack() {
        return $this->getExtraConfig('need_to_review_hack');
    }

    public function userHasAC(array $user = null) {
        if (!$user) {
            return false;
        }
        return DB::selectFirst([
            DB::lc(), "select 1 from best_ac_submissions",
            "where", [
                'submitter' => $user['username'],
                'problem_id' => $this->info['id']
            ]
        ]) != null;
    }

    public function preSubmitCheck() {
        return true;
    }

    public function additionalSubmissionComponentsCannotBeSeenByUser(array $user = null, UOJSubmission $submission) {
        return [];
    }

    public function getDataFolderPath() {
        return "/var/uoj_data/{$this->info['id']}";
    }

    public function getDataZipPath() {
        return "/var/uoj_data/{$this->info['id']}.zip";
    }

    public function getCandidateDataPath() {
		return "/var/svn/problem/{$this->info['id']}/cur/{$this->info['id']}/1";
    }

    public function getCandidateDataSVNPath() {
		return "/var/svn/problem/{$this->info['id']}";
    }

    public function getSVNRepoURL() {
        return "svn://".UOJContext::httpHost()."/problem/{$this->info['id']}";
    }

    public function getCandidateDataManager() {
        if (!$this->candidate_data_manager) {
            $this->candidate_data_manager = new UOJProblemCandidateDataManager($this);
        }
        return $this->candidate_data_manager;
    }

    public function getCandidateDataURI() {
		return $this->getUri('/data/candidate');
    }

    public function getDataFilePath($name = '') {
        return "zip://{$this->getDataZipPath()}#{$this->info['id']}/$name";
    }

    public function getCandidateDataFilePath($name = '', $cfg = []) {
        $cfg += [
            'security_check' => false
        ];
        $path = $this->getCandidateDataPath()."/$name";
        if ($cfg['security_check']) {
            $path = realpath($path);
            $data_path = realpath($this->getCandidateDataPath());
            if ($path === false || $data_path === false || !strStartWith($path, "{$data_path}/")) {
                return false;
            }
        }
        return $path;
    }

    public function getProblemConfArray(string $where = 'data') {
        if ($where === 'data') {
            return getUOJConf($this->getDataFilePath('problem.conf'));
        } elseif ($where === 'candidate') {
            return getUOJConf($this->getCandidateDataFilePath('problem.conf'));
        } else {
            return null;
        }
    }

    public function getProblemConf(string $where = 'data') {
        if ($where === 'data') {
            return UOJProblemConf::getFromFile($this->getDataFilePath('problem.conf'));
        } elseif ($where === 'candidate') {
            return UOJProblemConf::getFromFile($this->getCandidateDataFilePath('problem.conf'));
        } else {
            return null;
        }
    }

    public function getNonTraditionalJudgeType() {
        $conf = $this->getProblemConf();
        if (!($conf instanceof UOJProblemConf)) {
            return false;
        }
        return $conf->getNonTraditionalJudgeType();
    }

    public function syncData($user = null) {
	    return (new UOJProblemDataSynchronizer($this, $user))->sync();
    }

    public function addHackPoint($uploaded_input_file, $uploaded_output_file, $reason = null, $user = null) {
        if ($reason === null) {
            if (UOJHack::cur()) {
                $reason = [
                    'rejudge' => '自动重测本题所有获得100分的提交记录',
                    'hack_url' => HTML::url(UOJHack::cur()->getUri())
                ];
            } else {
                $reason = [];
            }
        }
        return (new UOJProblemDataSynchronizer($this, $user))->addHackPoint($uploaded_input_file, $uploaded_output_file, $reason);
    }

    public function uploadDataViaZipFile($new_data_zip) {
        return (new UOJProblemDataSynchronizer($this))->upload($new_data_zip);
    }

    public function updateCandidateDataFromArray($data) {
        return (new UOJProblemDataSynchronizer($this))->updateFromArray($data);
    }

    public function updateCandidateProblemConf($new_problem_conf) {
        return (new UOJProblemDataSynchronizer($this))->updateFromArray(['problem.conf' => $new_problem_conf]);
    }

    public function getPresentationMode() {
        return $this->getExtraConfig('presentation_mode');
    }

    public function queryPresentationInfo(array $user = null) {
        $pre = [
            'mode' => $this->getPresentationMode(),
            'submission' => [
                'requirement' => $this->getSubmissionRequirement()
            ]
        ];
        $content = $this->queryContent();

        if ($pre['mode'] == 'quiz') {
            $statement = json_decode($content['statement'], true);
            if (empty($statement)) {
                $pre += [
                    'quiz' => [
                        ['type' => 'html', 'html' => '<p>题目描述格式错误</p>']
                    ],
                ];
                return $pre;
            }
            $pre += [
                'quiz' => $statement
            ];
            return $pre;
        }

        $pre['mode'] = 'normal';
        mergeConfig($pre, [
            'statement' => $content['statement'],
            'submission' => [
                'format' => [
                    'normal' => true,
                    'zip' => $this->userCanUploadSubmissionViaZip($user)
                ]
            ],
            'custom_test' => [
                'requirement' => $this->getCustomTestRequirement(),
            ]
        ]);
        return $pre;
    }
}

UOJProblem::$table_for_content = 'problems_contents';
UOJProblem::$key_for_content = 'id';
UOJProblem::$fields_for_content = ['*'];
UOJProblem::$table_for_tags = 'problems_tags';
UOJProblem::$key_for_tags = 'problem_id';
