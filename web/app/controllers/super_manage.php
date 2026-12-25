<?php

requirePHPLib('judger');

if ($myUser == null || !isSuperUser($myUser)) {
	UOJResponse::page403();
}

$cur_tab = $_GET['tab'] ?? 'users';
$can_update_platform = Auth::id() === 'admin';
if ($cur_tab === 'update' || isset($_POST['submit-platform_update'])) {
    if (!$can_update_platform || $cur_tab !== 'update') {
        UOJResponse::page403();
    }
    $platform_update_form = new UOJForm('platform_update');
    $platform_update_form->submit_button_config = [
        'text' => '更新平台',
        'class_str' => 'btn btn-primary',
        'align' => 'left'
    ];
    $platform_update_form->succ_href = '/super-manage/update';
    $platform_update_form->handle = static function () {
        if (UOJContext::requestMethod() !== 'POST' || Auth::id() !== 'admin') {
            UOJResponse::page403();
        }
        $_SESSION['platform_update_result'] = UOJPlatformUpdate::pull();
    };
    $platform_update_form->runAtServer();
    $platform_update_result = $_SESSION['platform_update_result'] ?? null;
    unset($_SESSION['platform_update_result']);
}

$user_form = new UOJForm('user');
$user_form->addInput('username', 'text', '用户名', '',
	function ($username) {
		if (!validateUsername($username)) {
			return '用户名不合法';
		}
		if (!UOJUser::query($username)) {
			return '用户不存在';
		}
		return '';
	},
	null
);
$options = [
	'ban' => '封禁',
	'deblocking' => '解封',
	'login' => '登录',
	'delete-submissions' => '删除提交记录',
	'delete-blogs' => '删除所有博客'
];
$user_form->addSelect('op_type', $options, '操作类型', '');
$user_form->handle = function() {
	global $user_form;
	
	$username = $_POST['username'];
	switch ($_POST['op_type']) {
		case 'ban':
			DB::update([
				"update user_info",
				"set", ["usergroup" => 'B'],
				"where", ["username" => $username]
			]);
			break;
		case 'deblocking':
			DB::update([
				"update user_info",
				"set", ["usergroup" => 'U'],
				"where", ["username" => $username]
			]);
			break;
		case 'login':
			Auth::login($username);
			$user_form->succ_href = "/";
			break;
		case 'delete-submissions':
			$submissions = DB::selectAll([
				"select * from submissions",
				"where", ["submitter" => $username]
			]);
			$problem_ids = [];
			foreach ($submissions as $submission) {
				$problem_ids[] = $submission['problem_id'];
				
				$content = json_decode($submission['content'], true);
				unlink(UOJContext::storagePath().$content['file_name']);
				DB::delete([
					"delete from submissions",
					"where", ["id" => $submission['id']]
				]);
			}
			foreach ($problem_ids as $problem_id) {
				updateBestACSubmissions($username, $problem_id);
			}
			break;
		case 'delete-blogs':
			$blogs = DB::selectAll([
				"select id from blogs",
				"where", ["poster" => $username]
			]);
			foreach ($blogs as $blog) {
				UOJBlog::deleteByID($blog['id']);
			}
			break;
	}
};
$user_form->submit_button_config['smart_confirm'] = '';
$user_form->runAtServer();

$register_tmp_acm_team_form = new UOJForm('registertmpacmteam');
$register_tmp_acm_team_form->addTextArea('table', '队伍信息', '', 'validateNothing', null);
$register_tmp_acm_team_form->addInput('contest_name', 'text', 'ACM比赛名称', '某ACM比赛', 'validateNothing', null);
$register_tmp_acm_team_form->addInput(
	'expiration_time', 'text', '过期时间', date("Y-m-d H:i:s"),
	function($str, &$vdata) {
		try {
			$vdata['expiration_time'] = new DateTime($str);
		} catch (Exception $e) {
			return '无效时间格式';
		}
		return '';
	},
	null
);
$register_tmp_acm_team_form->handle = function(&$vdata) {
	$msg = '<pre>';
	
	$contest_name = UOJRequest::post('contest_name');
	$expiration_time = $vdata['expiration_time']->format('Y-m-d H:i:s');
	foreach (explode("\n", UOJRequest::post('table')) as $raw_line) {
		try {
			if (trim($raw_line) === '') {
				continue;
			}
			$team = UOJUser::registerTmpACMTeamAccountFromText($raw_line, $contest_name, $expiration_time);
			$msg .= $team['username'].' : success';
		} catch (Exception $e) {
			$msg .= $raw_line.' : '.$e->getMessage(); 
		}
		$msg .= "\n";
	}
	$msg .= '</pre>';
	UOJResponse::message($msg);
};
$register_tmp_acm_team_form->runAtServer();

$blog_link_contests = new UOJForm('blog_link_contests');
$blog_link_contests->addInput('blog_id', 'text', '博客ID', '', 'validateBlogId', null);
$blog_link_contests->addInput('contest_id', 'text', '比赛ID', '', 'validateContestId', null);
$blog_link_contests->addInput('title', 'text', '标题', '', 'validateNothing', null);
$options = [
	'add' => '添加',
	'del' => '删除'
];
$blog_link_contests->addSelect('op_type', $options, '操作类型', '');
$blog_link_contests->handle = function() {
	$blog_id = $_POST['blog_id'];
	$contest_id = $_POST['contest_id'];
	$str = DB::selectFirst([
		"select * from contests",
		"where", ["id" => $contest_id]
	]);
	$all_config = json_decode($str['extra_config'], true);
	$config = isset($all_config['links']) ? $all_config['links'] : [];

	$n = count($config);
	
	if ($_POST['op_type'] == 'add') {
		$row = [];
		$row[0] = $_POST['title'];
		$row[1] = $blog_id;
		$config[$n] = $row;
	}
	if ($_POST['op_type'] == 'del') {
		for ($i = 0; $i < $n; $i++)
			if ($config[$i][1] == $blog_id) {
				$config[$i] = $config[$n - 1];
				unset($config[$n - 1]);
				break;
			}
	}

	$all_config['links'] = $config;
	$str = json_encode($all_config);
	DB::update([
		"update contests",
		"set", ["extra_config" => $str],
		"where", ["id" => $contest_id]
	]);
};
$blog_link_contests->runAtServer();

$blog_link_index = new UOJForm('blog_link_index');
$blog_link_index->addInput('blog_id2', 'text', '博客ID', '', 'validateBlogId', null);
$blog_link_index->addInput('blog_level', 'text', '置顶级别（删除不用填）', '0',
	function ($x) {
		if (!validateUInt($x)) return '数字不合法';
		if ($x > 3) return '该级别不存在';
		return '';
	},
	null
);
$options = [
	'add' => '添加',
	'del' => '删除'
];
$blog_link_index->addSelect('op_type2', $options, '操作类型', '');
$blog_link_index->handle = function() {
	$blog_id = $_POST['blog_id2'];
	$blog_level = $_POST['blog_level'];
	if ($_POST['op_type2'] == 'add') {
		$res = DB::selectFirst([
			"select * from important_blogs",
			"where", ["blog_id" => $blog_id]
		]);
		if ($res) {
			DB::update([
				"update important_blogs",
				"set", ["level" => $blog_level],
				"where", ["blog_id" => $blog_id]
			]);
		} else {
			DB::insert([
				"insert into important_blogs",
				"(blog_id, level)",
				"values", DB::tuple([$blog_id, $blog_level])
			]);
		}
	}
	if ($_POST['op_type2'] == 'del') {
		DB::delete([
			"delete from important_blogs",
			"where", ["blog_id" => $blog_id]
		]);
	}
};
$blog_link_index->runAtServer();

$blog_deleter = new UOJForm('blog_deleter');
$blog_deleter->addInput('blog_del_id', 'text', '博客ID', '', 'validateBlogId', null);
$blog_deleter->handle = function(&$vdata) {
	UOJBlog::deleteByID($_POST['blog_del_id']);
};
$blog_deleter->runAtServer();

$blog_deleter2 = new UOJForm('blog_interval_deleter');
$blog_deleter2->addInput('blog_del_L', 'text', '起始博客ID', '', 'validateBlogId', null);
$blog_deleter2->addInput('blog_del_R', 'text', '结束博客ID', '', 'validateBlogId', null);
$blog_deleter2->handle = function() {
	for ($id = $_POST['blog_del_L']; $id <= $_POST['blog_del_R']; $id++) {
		UOJLog::error("super: delete blog $id");
		UOJBlog::deleteByID($id);
	}
};
$blog_deleter2->runAtServer();

$comment_hider = new UOJForm('comment_hider');
$comment_hider->addInput('comment_hide_id', 'text', '评论ID（可从HTML源码中找到）', '', 'validateCommentId', null);
$comment_hider->addTextArea(
	'comment_hide_reason', '理由（理由为空表示解除隐藏）',
	'该评论（选择：疑似为无意义的乱码/涉嫌辱骂他人/涉嫌发表致页面卡顿的内容/涉嫌黄赌毒/涉嫌违法内容），已被管理员隐藏',
	'validateString', null
);
$comment_hider->handle = function(&$vdata) {
	$vdata['comment_hide_id']->hide($_POST['comment_hide_reason']);
};
$comment_hider->runAtServer();

$contest_submissions_deleter = new UOJForm('contest_submissions');
$contest_submissions_deleter->addInput('contest_id', 'text', '比赛ID', '', 'validateContestId', null);
$contest_submissions_deleter->handle = function() {
	$contest = UOJContest::query($_POST['contest_id']);
	
	$contest_problems = DB::selectAll([
		"select problem_id from contests_problems",
		"where", ["contest_id" => $contest->info['id']]
	]);
	foreach ($contest_problems as $problem) {
		$submissions = DB::selectAll([
			"select * from submissions",
			"where", [
				"problem_id" => $problem['problem_id'],
				["submit_time", "<", $contest->info['start_time_str']]
			]
		]);
		foreach ($submissions as $submission) {
			$content = json_decode($submission['content'], true);
			unlink(UOJContext::storagePath().$content['file_name']);
			DB::delete([
				"delete from submissions",
				"where", ["id" => $submission['id']]
			]);
			updateBestACSubmissions($submission['submitter'], $submission['problem_id']);
		}
	}
};
$contest_submissions_deleter->runAtServer();

$custom_test_deleter = new UOJForm('custom_test_deleter');
$custom_test_deleter->addInput('last', 'text', '删除末尾记录', '5',
	function ($x, &$vdata) {
		if (!validateUInt($x)) {
			return '不合法';
		}
		$vdata['last'] = $x;
		return '';
	},
	null
);
$custom_test_deleter->handle = function(&$vdata) {
	$all = DB::selectAll([
		"select * from custom_test_submissions",
		"order by id asc",
		DB::limit($vdata['last'])
	]);
	foreach ($all as $submission) {
		$content = json_decode($submission['content'], true);
		unlink(UOJContext::storagePath().$content['file_name']);
	}
	DB::delete([
		"delete from custom_test_submissions",
		"order by id asc",
		DB::limit($vdata['last'])
	]);
};
$custom_test_deleter->runAtServer();

$banlist_cols = ['username', 'usergroup'];
$banlist_config = [];
$banlist_header_row = <<<EOD
<tr>
	<th>用户名</th>
</tr>
EOD;
$banlist_print_row = function($row) {
	$hislink = getUserLink($row['username']);
	echo <<<EOD
	<tr>
		<td>{$hislink}</td>
	</tr>
	EOD;
};


$active_user_rule_form = new UOJForm('active_user_rule');
$active_user_rule_form->addInput('M', 'number', 'M', UOJContext::getMeta('active_duration_M'),
	function ($x, &$vdata) {
		if (!validateUInt($x)) {
			return '不合法';
		}
		$vdata['M'] = (int)$x;
		return '';
	},
	null
);
$active_user_rule_form->handle = function(&$vdata) {
	UOJContext::setMeta('active_duration_M', $vdata['M']);
	UOJRanklist::updateActiveUserList();
};
$active_user_rule_form->runAtServer();

$submission_frequency = UOJContext::getMeta('submission_frequency');
$submission_frequency_form = new UOJForm('submission_frequency');
$submission_frequency_form->addSelect('submission_frequency_interval', [
	'PT1S' => '1 秒',
	'PT10S' => '10 秒',
	'PT1M' => '1 分钟',
	'PT10M' => '10 分钟',
	'PT30M' => '30 分钟',
	'PT1H' => '1 小时',
], '时间间隔', $submission_frequency['interval']);
$submission_frequency_form->addInput('submission_frequency_limit', 'number', '最大提交次数', $submission_frequency['limit'], function ($x, &$vdata) {
	if (!validateUInt($x)) {
		return '不合法';
	}
	$vdata['limit'] = (int)$x;
	return '';
}, null);
$submission_frequency_form->handle = function (&$vdata) {
	UOJContext::setMeta('submission_frequency', [
		'interval' => UOJRequest::post('submission_frequency_interval'),
		'limit' => $vdata['limit'],
	]);
};
$submission_frequency_form->runAtServer();

$gpu_servers_form = new UOJForm('gpu_servers');
$gpu_servers_form->input_config = ['class' => 'col-sm-9'];
$gpu_servers_form->addInput('gpu_servers', ['type' => 'text', 'placeholder' => 'http://gpu1.example.edu:10090;https://gpu2.example.edu'],
    'GPU 评测机地址', UOJContext::getMeta('gpu_servers') ?? '',
    function ($value, &$vdata) {
        try {
            $vdata['gpu_servers'] = implode(';', UOJGpuClient::servers($value));
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }, null);
$gpu_servers_form->addInput('gpu_server_token', ['type' => 'password', 'autocomplete' => 'new-password',
    'placeholder' => UOJContext::getMeta('gpu_server_token') ? '已设置，留空保持不变' : '粘贴评测端生成的令牌'],
    '共享令牌', '', function ($token, &$vdata) {
        if (!is_string($token) || ($token !== '' && !UOJGpuClient::validToken($token))) {
            return '令牌需为 32 至 128 位字母、数字、下划线或短横线。';
        }
        $vdata['gpu_server_token'] = $token;
    }, null);
$gpu_servers_form->handle = function (&$vdata) {
    if ($vdata['gpu_servers'] !== '' && !$vdata['gpu_server_token'] && !UOJContext::getMeta('gpu_server_token')) {
        UOJResponse::message('首次添加 GPU 评测机时请填写共享令牌。');
    }
    DB::startTransaction();
    try {
        if (($vdata['gpu_server_token'] !== '' && !UOJContext::setMeta('gpu_server_token', $vdata['gpu_server_token']))
            || !UOJContext::setMeta('gpu_servers', $vdata['gpu_servers'])) {
            throw new RuntimeException();
        }
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        UOJResponse::message('GPU 评测机配置保存失败，请检查 meta 表。');
    }
};
$gpu_servers_form->runAtServer();

function super_manage_render_batch_report(string $title, array $success, array $failed): string {
        $html = '<h3>'.HTML::escape($title).'</h3>';
        if ($success) {
                $html .= '<h4>成功</h4><ul>';
                foreach ($success as $line) {
                        $html .= '<li>'.$line.'</li>';
                }
                $html .= '</ul>';
        }
        if ($failed) {
                $html .= '<h4>失败</h4><ul>';
                foreach ($failed as $line) {
                        $html .= '<li>'.$line.'</li>';
                }
                $html .= '</ul>';
        }
        if (!$success && !$failed) {
                $html .= '<p>没有可显示的结果。</p>';
        }
        return $html;
}

function super_manage_format_bytes($size): string {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = max(0, (float)$size);
        $idx = 0;
        while ($size >= 1024 && $idx + 1 < count($units)) {
                $size /= 1024;
                $idx++;
        }
        return number_format($size, $idx === 0 ? 0 : 2) . ' ' . $units[$idx];
}

if (isset($_POST['problem_import_submit'])) {
        crsf_defend();

        $tmp_name = UOJForm::uploadedFileTmpName('problem_import_file');
        if ($tmp_name === null) {
                UOJResponse::message('请上传题包压缩文件。');
        }

        try {
                $bank = UOJRequest::post('problem_bank');
                if (!in_array($bank, ['regular', 'ai'], true)) {
                        throw new Exception('请选择导入的目标题库。');
                }
                $report = UOJProblemBatchManager::importFromArchive($tmp_name, ['gpu' => $bank === 'ai']);
                $success = [];
                foreach ($report['success'] as $row) {
                        $success[] = '源包 '.HTML::escape($row['path']).' 导入为 '
                                .HTML::link("/problem/{$row['number']}", '#'.$row['number'].' '.$row['title']);
                }
                $failed = [];
                foreach ($report['failed'] as $row) {
                        $failed[] = '源包 '.HTML::escape($row['path']).'：'.HTML::escape($row['error']);
                }

                UOJResponse::message(super_manage_render_batch_report('批量导入完成', $success, $failed));
        } catch (Exception $e) {
                UOJResponse::message('导入失败：'.HTML::escape($e->getMessage()));
        }
}

$problem_batch_export_form = new UOJForm('problem_batch_export');
$problem_batch_export_form->addTextArea('export_problem_ids', '题号列表', '', 'validateNothing', null);
$problem_batch_export_form->submit_button_config['text'] = '导出协议包';
$problem_batch_export_form->handle = function() {
        $ids = UOJProblemBatchManager::parseProblemIdList(UOJRequest::post('export_problem_ids'));
        $res = UOJProblemBatchManager::exportToArchive($ids);
        UOJResponse::xsendfile($res['zip_path'], [
                'mimetype' => 'application/zip',
                'attachment' => $res['download_name']
        ]);
};
$problem_batch_export_form->runAtServer();

$problem_batch_tag_form = new UOJForm('problem_batch_tag');
$problem_batch_tag_form->addTextArea('tag_problem_ids', '题号列表', '', 'validateNothing', null);
$problem_batch_tag_form->addInput('tags', 'text', '标签列表', '', 'validateNothing', null);
$problem_batch_tag_form->addSelect('tag_mode', [
        'add' => '追加这些标签',
        'replace' => '设置为这些标签',
        'remove' => '移除这些标签',
        'clear' => '清空所有标签'
], '操作类型', 'add');
$problem_batch_tag_form->submit_button_config['text'] = '执行标签操作';
$problem_batch_tag_form->handle = function() {
        $ids = UOJProblemBatchManager::parseProblemIdList(UOJRequest::post('tag_problem_ids'));
        $mode = UOJRequest::post('tag_mode');
        $tags = $mode === 'clear' ? [] : UOJProblemBatchManager::parseTags(UOJRequest::post('tags'));

        $success = [];
        $failed = [];
        foreach ($ids as $id) {
                $problem = UOJProblem::query(UOJProblem::resolveNumber($id));
                if (!$problem) {
                        $failed[] = '题目 #'.$id.' 不存在';
                        continue;
                }
                try {
                        $new_tags = UOJProblemBatchManager::updateProblemTags($problem, $tags, $mode);
                        $success[] = HTML::link($problem->getUri(), '#'.$problem->publicNumber()).'：'
                                .HTML::escape($new_tags ? implode(', ', $new_tags) : '(无标签)');
                } catch (Exception $e) {
                        $failed[] = '题目 #'.$id.'：'.HTML::escape($e->getMessage());
                }
        }
        UOJResponse::message(super_manage_render_batch_report('批量标签操作完成', $success, $failed));
};
$problem_batch_tag_form->runAtServer();

$problem_batch_visibility_form = new UOJForm('problem_batch_visibility');
$problem_batch_visibility_form->addTextArea('visibility_problem_ids', '题号列表', '', 'validateNothing', null);
$problem_batch_visibility_form->addSelect('visibility', [
        'hidden' => '设为隐藏',
        'visible' => '设为公开'
], '可见性', 'visible');
$problem_batch_visibility_form->submit_button_config['text'] = '执行显隐操作';
$problem_batch_visibility_form->handle = function() {
        $ids = UOJProblemBatchManager::parseProblemIdList(UOJRequest::post('visibility_problem_ids'));
        $is_hidden = UOJRequest::post('visibility') === 'hidden';

        $success = [];
        $failed = [];
        foreach ($ids as $id) {
                $problem = UOJProblem::query(UOJProblem::resolveNumber($id));
                if (!$problem) {
                        $failed[] = '题目 #'.$id.' 不存在';
                        continue;
                }
                try {
                        UOJProblemBatchManager::updateProblemVisibility($problem, $is_hidden);
                        $success[] = HTML::link($problem->getUri(), '#'.$id).'：'
                                .($is_hidden ? '已隐藏' : '已公开');
                } catch (Exception $e) {
                        $failed[] = '题目 #'.$id.'：'.HTML::escape($e->getMessage());
                }
        }
        UOJResponse::message(super_manage_render_batch_report('批量显隐操作完成', $success, $failed));
};
$problem_batch_visibility_form->runAtServer();

$can_use_problem_tail_delete = Auth::id() === 'admin';
$problem_tail_delete_form = new UOJForm('problem_tail_delete');
$problem_tail_delete_form->addInput('first_delete_problem_id', 'text', '下一道题号 x', '', function($x, &$vdata) {
        if (UOJProblem::parseNumber($x) === null) {
                return '请填写起始题号，例如 123 或 G5。';
        }
        $vdata['first_delete_problem_id'] = $x;
        return '';
}, null);
$problem_tail_delete_form->submit_button_config['text'] = '删除尾部题目并回滚题号';
$problem_tail_delete_form->submit_button_config['class_str'] = 'btn btn-danger';
$problem_tail_delete_form->submit_button_config['smart_confirm'] = '';
$problem_tail_delete_form->handle = function(&$vdata) {
        global $can_use_problem_tail_delete;
        if (!$can_use_problem_tail_delete) {
                UOJResponse::page403();
        }
        $res = UOJProblemBatchManager::deleteProblemTailFrom($vdata['first_delete_problem_id']);
        $success = [];
        if ($res['deleted_ids']) {
                $first_id = $res['deleted_ids'][0];
                $last_id = $res['deleted_ids'][count($res['deleted_ids']) - 1];
                $success[] = "已删除题目区间 #{$first_id} ~ #{$last_id}，共 {$res['deleted_count']} 题";
        } else {
                $success[] = '没有题目需要删除';
        }
        $success[] = "该题库下次新建题目的题号将从 #{$res['next_problem_id']} 开始";
        UOJResponse::message(super_manage_render_batch_report('尾部题目回滚完成', $success, []));
};
$problem_tail_delete_form->runAtServer();

$can_manage_database_backup = Auth::id() === 'admin';
$database_targets = $can_manage_database_backup ? UOJDatabaseBackup::getTargets() : [];
$database_backups_by_target = [];
$database_backup_options_by_target = [];
$database_backup_create_forms = [];
$database_restore_forms = [];
if ($can_manage_database_backup) {
        foreach ($database_targets as $target_key => $target_cfg) {
                $database_backups_by_target[$target_key] = UOJDatabaseBackup::listBackups($target_key);
                $database_backup_options_by_target[$target_key] = [];
                foreach ($database_backups_by_target[$target_key] as $item) {
                        $database_backup_options_by_target[$target_key][$item['name']] = $item['name'];
                }

                $database_backup_create_forms[$target_key] = new UOJForm("database_backup_create_{$target_cfg['form_key']}");
                $database_backup_create_forms[$target_key]->submit_button_config['text'] = '创建并下载' . $target_cfg['label'] . '备份';
                $database_backup_create_forms[$target_key]->submit_button_config['class_str'] = 'btn btn-primary';
                $database_backup_create_forms[$target_key]->handle = function() use ($can_manage_database_backup, $target_key) {
                        if (!$can_manage_database_backup) {
                                UOJResponse::page403();
                        }
                        $res = UOJDatabaseBackup::createBackup($target_key);
                        UOJResponse::xsendfile($res['path'], [
                                'mimetype' => 'application/sql',
                                'attachment' => $res['download_name']
                        ]);
                };
                $database_backup_create_forms[$target_key]->runAtServer();

                $database_restore_forms[$target_key] = new UOJForm("database_restore_{$target_cfg['form_key']}");
                $database_restore_forms[$target_key]->addSelect('backup_name', $database_backup_options_by_target[$target_key] ?: ['' => '暂无可用备份'], '服务器备份', '');
                $database_restore_forms[$target_key]->extra_validator = function() use ($database_backup_options_by_target, $target_key) {
                        return $database_backup_options_by_target[$target_key] ? '' : '当前没有可用于恢复的服务器备份';
                };
                $database_restore_forms[$target_key]->submit_button_config['text'] = '用所选备份恢复' . $target_cfg['label'];
                $database_restore_forms[$target_key]->submit_button_config['class_str'] = 'btn btn-danger';
                $database_restore_forms[$target_key]->submit_button_config['confirm_text'] = '你真的要用所选备份覆盖当前数据库吗？系统会先自动创建一份恢复前备份。';
                $database_restore_forms[$target_key]->handle = function() use ($can_manage_database_backup, $database_backup_options_by_target, $target_key, $target_cfg) {
                        if (!$can_manage_database_backup) {
                                UOJResponse::page403();
                        }
                        $backup_name = UOJRequest::post('backup_name');
                        if (!isset($database_backup_options_by_target[$target_key][$backup_name])) {
                                UOJResponse::message('请选择有效的备份文件');
                        }
                        $res = UOJDatabaseBackup::restoreFromBackupName($target_key, $backup_name, true);
                        $msg = '<h3>数据库恢复完成</h3>';
                        $msg .= '<p>已从 <code>' . HTML::escape($res['source_name']) . '</code> 恢复' . HTML::escape($target_cfg['label']) . '。</p>';
                        if ($res['safety_backup']) {
                                $msg .= '<p>恢复前自动备份：<code>' . HTML::escape($res['safety_backup']['download_name']) . '</code></p>';
                        }
                        UOJResponse::message($msg);
                };
                $database_restore_forms[$target_key]->runAtServer();
        }
}

$safemode_notice = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['form_safemode'])) {
                crsf_defend();
                $enable = ($_POST['safemode'] ?? '0') === '1';
                $cfg = contest_security_mode_config();
                if ($enable) {
                        if (!$cfg['enabled']) {
                                contest_security_mode_generate_login_codes(300);
                                $safemode_notice = '比赛隔离模式已开启，并生成了 300 个新验证码。';
                        } else {
                                contest_security_mode_set_config([
                                        'enabled' => true,
                                        'version' => $cfg['version'],
                                        'last_batch_id' => $cfg['last_batch_id'],
                                        'last_generated_at' => $cfg['last_generated_at']
                                ]);
                                $safemode_notice = '比赛隔离模式已保持开启。';
                        }
                } else {
                        contest_security_mode_disable();
                        $safemode_notice = '比赛隔离模式已关闭。';
                }
        } elseif (isset($_POST['form_safemode_regen'])) {
                crsf_defend();
                $count = isset($_POST['safemode_code_count']) && validateUInt($_POST['safemode_code_count'])
                        ? (int)$_POST['safemode_code_count']
                        : 300;
                $count = max(1, min(1000, $count));
                contest_security_mode_generate_login_codes($count);
                $safemode_notice = "已重新生成 {$count} 个验证码，并使此前的验证码全部失效。";
        }
}

$safemode_cfg = contest_security_mode_config();
$safemode_stats = contest_security_mode_get_code_stats();
$safemode_codes = contest_security_mode_get_codes(true);
$safemode_code_lines = implode("\n", array_map(function($row) {
        return contest_security_mode_display_login_code($row['code']);
}, $safemode_codes));
$db_cli_path = UOJContext::documentRoot() . '/app/db_cli.php';

if ($cur_tab === 'database' && !$can_manage_database_backup) {
        UOJResponse::page403();
}
if ($can_manage_database_backup && isset($_GET['download-db-target']) && isset($_GET['download-db-backup'])) {
        try {
                $path = UOJDatabaseBackup::resolveBackupPath($_GET['download-db-target'], $_GET['download-db-backup']);
                UOJResponse::xsendfile($path, [
                        'mimetype' => 'application/sql',
                        'attachment' => basename($path)
                ]);
        } catch (Exception $e) {
                UOJResponse::message('下载失败：' . HTML::escape($e->getMessage()));
        }
}

$tabs_info = [
	'users' => [
		'name' => '用户操作',
		'url' => "/super-manage/users"
	],
	/*'tmp-users' => [
		'name' => '临时用户管理',
		'url' => '/super-manage/tmp-users'
	],*/
	'blogs' => [
		'name' => '博客管理',
		'url' => "/super-manage/blogs"
	],
        'database' => [
                'name' => '数据库',
                'url' => '/super-manage/database'
        ],
        'update' => [
                'name' => '平台更新',
                'url' => '/super-manage/update'
        ],
        'problems' => [
                'name' => '题目批量',
                'url' => '/super-manage/problems'
        ],
	/*
	'submissions' => [
		'name' => '提交记录',
		'url' => "/super-manage/submissions"
	],
	'custom-test' => [
		'name' => '自定义测试',
		'url' => '/super-manage/custom-test'
	],
	'non-trad-problems' => [
		'name' => '非传统题',
		'url' => "/super-manage/non-trad-problems"
	],*/
	'click-zan' => [
		'name' => '管理须知',
		'url' => '/super-manage/click-zan'
	],/*
	'search' => [
		'name' => '搜索管理',
		'url' => '/super-manage/search'
	],*/
	'meta' => [
		'name' => '参数设置',
		'url' => '/super-manage/meta'
	]
];
if (!$can_manage_database_backup) {
        unset($tabs_info['database']);
}
if (!$can_update_platform) {
        unset($tabs_info['update']);
}

//isset($tabs_info[$cur_tab]) || UOJResponse::page404();

requireLib('shjs');
requireLib('morris');

?>
<?php echoUOJPageHeader('系统管理') ?>
<div class="row">
	<div class="col-sm-3">
		<?= HTML::tablist($tabs_info, $cur_tab, 'nav-pills nav-stacked') ?>
	</div>
	
	<div class="col-sm-9">
		<?php if ($cur_tab === 'users'): ?>
			<?php
				foreach ([1, 10, 60, 100] as $min) {
					$recent = clone UOJTime::$time_now;
					$recent->sub(new DateInterval("PT{$min}M"));
					echo "<h3>最近{$min}分钟内访问过OJ的用户数：";
					echo DB::selectCount([
						"select count(*) from user_info",
						"where", [["last_login_time", ">=", UOJTime::time2str($recent)]]
					]);
					echo '</h3>';
				}
			?>
			<h3>最近1分钟内访问OJ的用户：</h3>
			<table class="table table-hover">
				<thead>
					<tr>
						<th>#</th>
						<th>时间</th>
						<th>用户名</th>
					</tr>
				</thead>
				<tbody>
				<?php
					$recent = clone UOJTime::$time_now;
					$recent->sub(new DateInterval("PT1M"));
					$res = DB::selectAll([
						"select * from user_info",
						"where", [["last_login_time", ">=", UOJTime::time2str($recent)]],
						"order by last_login_time desc"
					]);
					foreach ($res as $key => $user) {
						echo '<tr>', '<td>', $key + 1, '</td>', '<td>', $user['last_login_time'], '</td>', '<td>', getUserLink($user['username'], $user['rating']), '</td>', '</tr>';
					}
				?>
				</tbody>
			</table>
			
			<?php $user_form->printHTML(); ?>
			<h3>封禁名单</h3>
			<?php echoLongTable($banlist_cols, 'user_info', ["usergroup" => 'B'], '', $banlist_header_row, $banlist_print_row, $banlist_config) ?>
		<?php elseif ($cur_tab === 'tmp-users'): ?>
			<h4>ACM比赛的队伍临时账号注册</h4>
			<p>一行一个队伍，格式形如 “miketeam,123456,mike@uoj.ac,Mike代表队,2,李麦克,麦麦大学,张麦克,克克大学”，依次表示用户名、密码、邮箱、队伍名、队伍人数、每个队员的姓名和单位信息。</p>
			<p>注意分隔符为英文逗号。解析时调用的是 PHP 的 str_getcsv 函数，遇到特殊字符请遵照 CSV 格式进行编码。</p>
			<?php $register_tmp_acm_team_form->printHTML(); ?>
		<?php elseif ($cur_tab === 'blogs'): ?>
			<div>
				<h4>添加到比赛链接</h4>
				<?php $blog_link_contests->printHTML(); ?>
			</div>

			<div>
				<h4>添加到公告</h4>
				<?php $blog_link_index->printHTML(); ?>
			</div>
		
			<div>
				<h4>删除博客</h4>
				<?php $blog_deleter->printHTML(); ?>
				
				<h4>批量删除博客（慎用！一定要看清ID！写错了的话没有挽救措施！）</h4>
				<?php $blog_deleter2->printHTML(); ?>
			</div>

			<div>
				<h4>隐藏评论</h4>
				<?php $comment_hider->printHTML(); ?>
			</div>
                <?php elseif ($cur_tab === 'update'): ?>
                        <div class="panel panel-default">
                                <div class="panel-heading">平台更新</div>
                                <div class="panel-body">
                                        <?php if ($platform_update_result !== null): ?>
                                                <div role="status" class="alert alert-<?= $platform_update_result['ok'] ? 'success' : 'danger' ?>">
                                                        <?= HTML::escape($platform_update_result['message']) ?>
                                                </div>
                                        <?php endif ?>
                                        <p>在容器的项目根目录执行 <code>git pull --ff-only</code>，从当前分支的上游拉取更新。</p>
                                        <p class="text-muted">分支已分叉或更新会覆盖本地修改时，Git 会停止更新。容器不会重启。</p>
                                        <?php $platform_update_form->printHTML() ?>
                                </div>
                        </div>
                <?php elseif ($cur_tab === 'database'): ?>
                        <div class="panel panel-default">
                                <div class="panel-heading">使用说明</div>
                                <div class="panel-body">
                                        <p>这里的数据库备份与恢复只对 <code>admin</code> 开放。主站数据库和卡牌数据库完全分开操作，互不覆盖。</p>
                                        <p>新备份会按真实库名保存在 <code>app/storage/db-backup/&lt;database_name&gt;</code> 下；之前留在旧目录里的备份也会继续显示并可直接恢复。</p>
                                </div>
                        </div>

                        <?php foreach ($database_targets as $target_key => $target_cfg): ?>
                                <div class="panel panel-default">
                                        <div class="panel-heading"><?= HTML::escape($target_cfg['label']) ?></div>
                                        <div class="panel-body">
                                                <p>目标库：<code><?= HTML::escape($target_cfg['database']) ?></code>。导出内容包含表结构、数据、触发器、事件和存储过程。</p>
                                                <?php $database_backup_create_forms[$target_key]->printHTML(); ?>
                                                <hr />
                                                <p>恢复前系统会自动再打一份“恢复前备份”。这个操作会覆盖当前目标库内容。</p>
                                                <?php $database_restore_forms[$target_key]->printHTML(); ?>
                                        </div>
                                </div>

                                <div class="panel panel-default">
                                        <div class="panel-heading"><?= HTML::escape($target_cfg['label']) ?>服务器现有备份</div>
                                        <div class="panel-body">
                                                <?php if ($database_backups_by_target[$target_key]): ?>
                                                        <table class="table table-bordered table-hover">
                                                                <thead>
                                                                        <tr>
                                                                                <th>文件名</th>
                                                                                <th>大小</th>
                                                                                <th>时间</th>
                                                                                <th>操作</th>
                                                                        </tr>
                                                                </thead>
                                                                <tbody>
                                                                <?php foreach ($database_backups_by_target[$target_key] as $item): ?>
                                                                        <tr>
                                                                                <td><code><?= HTML::escape($item['name']) ?></code></td>
                                                                                <td><?= super_manage_format_bytes($item['size']) ?></td>
                                                                                <td><?= date('Y-m-d H:i:s', $item['mtime']) ?></td>
                                                                                <td><a href="/super-manage/database?download-db-target=<?= urlencode($target_key) ?>&download-db-backup=<?= urlencode($item['name']) ?>">下载</a></td>
                                                                        </tr>
                                                                <?php endforeach ?>
                                                                </tbody>
                                                        </table>
                                                <?php else: ?>
                                                        <p>当前还没有服务器备份。</p>
                                                <?php endif ?>
                                        </div>
                                </div>
                        <?php endforeach ?>

                        <div class="panel panel-default">
                                <div class="panel-heading">命令行恢复</div>
                                <div class="panel-body">
                                        <p>如果数据库本身还在，只是数据不对、不全，或者缺了几张表，可以直接在服务器上运行下面这组命令：</p>

<pre>php <?= HTML::escape($db_cli_path) ?> backup <?= HTML::escape(UOJConfig::$data['database']['database']) ?>
php <?= HTML::escape($db_cli_path) ?> backup card_game_new
php <?= HTML::escape($db_cli_path) ?> list
php <?= HTML::escape($db_cli_path) ?> restore <?= HTML::escape(UOJConfig::$data['database']['database']) ?> /path/to/uoj-backup.sql
php <?= HTML::escape($db_cli_path) ?> restore card_game_new /path/to/card-game-backup.sql</pre>
                                        <p>这里直接使用真实库名，不再额外引入 <code>main</code> 之类的别名。</p>
                                </div>
                        </div>
                <?php elseif ($cur_tab === 'problems'): ?>
                        <div class="panel panel-default">
                                <div class="panel-heading">题目导出</div>
                                <div class="panel-body">
                                        <p>导出结果为一个批量压缩包，里面每个文件都是一个单题包；单题包内部固定为 <code>title.txt</code>、<code>statement.md</code>、<code>data.zip</code>。</p>
                                        <p>题包不指定站内题号或比赛。导入时由目标题库独立编号。题号列表支持 <code>1,3-5,G1,G3-G5</code>，批量标签和显隐操作也使用此格式。</p>
                                        <?php $problem_batch_export_form->printHTML(); ?>
                                </div>
                        </div>

                        <div class="panel panel-default">
                                <div class="panel-heading">批量导入题包</div>
                                <div class="panel-body">
                                        <p>上传一个总压缩包。系统会自动识别其中的多个单题包并逐题导入；如果上传的本身就是单题包，也会按单题处理。</p>
                                        <p>单题包内部固定读取 <code>title.txt</code>、<code>statement.md</code>、<code>data.zip</code>；如果是目录形式，也支持用 <code>data/</code> 目录代替 <code>data.zip</code>。导入后默认隐藏、默认无标签，不会根据包内信息直接挂比赛。</p>
                                        <p>协议只有一版：单题包内部固定为 <code>title.txt</code>、<code>statement.md</code>、<code>data.zip</code>。外层压缩包只作为批量承载多个单题包的容器。</p>
                                        <form method="post" enctype="multipart/form-data" class="form-horizontal">
                                                <input type="hidden" name="_token" value="<?= crsf_token() ?>">
                                                <input type="hidden" name="problem_import_submit" value="1">
                                                <div class="form-group">
                                                        <label for="input-problem-bank" class="col-sm-2 control-label">目标题库</label>
                                                        <div class="col-sm-6">
                                                                <select class="form-control" id="input-problem-bank" name="problem_bank" required>
                                                                        <option value="">请选择题库</option>
                                                                        <option value="regular">普通题库（CPU）</option>
                                                                        <option value="ai">AI手撕题库（GPU）</option>
                                                                </select>
                                                                <p class="help-block">同一批题目导入同一个题库，创建后不能转库。AI手撕题库使用独立的 G 题号。</p>
                                                        </div>
                                                </div>
                                                <div class="form-group">
                                                        <label for="input-problem-import-file" class="col-sm-2 control-label">题包压缩文件</label>
                                                        <div class="col-sm-6">
                                                                <input type="file" class="form-control" id="input-problem-import-file" name="problem_import_file" accept=".zip" />
                                                        </div>
                                                </div>
                                                <div class="form-group">
                                                        <div class="text-center" style="text-align: center;">
                                                                <button type="submit" class="btn btn-primary">开始导入</button>
                                                        </div>
                                                </div>
                                        </form>
                                </div>
                        </div>

                        <div class="panel panel-default">
                                <div class="panel-heading">批量设置标签</div>
                                <div class="panel-body">
                                        <p>题号支持空格、逗号、换行和区间，如 <code>100-105 108 110</code>。</p>
                                        <?php $problem_batch_tag_form->printHTML(); ?>
                                </div>
                        </div>

                        <div class="panel panel-default">
                                <div class="panel-heading">批量显隐藏</div>
                                <div class="panel-body">
                                        <p>批量公开时会沿用现有规则：若题目仍处于未结束比赛中，则不会被公开。</p>
                                        <?php $problem_batch_visibility_form->printHTML(); ?>
                                </div>
                        </div>

                        <?php if ($can_use_problem_tail_delete): ?>
                        <div class="panel panel-default">
                                <div class="panel-heading">删除尾部题目并回滚题号</div>
                                <div class="panel-body">
                                        <p>普通题库已分配至 <?= UOJProblem::lastNumber(false) ?>，AI手撕题库已分配 <?= UOJProblem::lastNumber(true) ?> 个题号。</p>
                                        <p>输入 <code>123</code> 删除普通题库从 #123 开始的全部题目。输入 <code>G5</code> 删除 AI手撕题库从 #G5 开始的全部题目。仅回滚所选题库的题号，另一题库保持不变。</p>
                                        <p>此操作只适合回滚最近批量导入出来的尾部题目；若目标题目仍在比赛中，系统会直接拒绝删除。</p>
                                        <?php $problem_tail_delete_form->printHTML(); ?>
                                </div>
                        </div>
                        <?php endif ?>
		<?php elseif ($cur_tab === 'submissions'): ?>
			<div>
				<h4>删除赛前提交记录</h4>
				<?php $contest_submissions_deleter->printHTML(); ?>
			</div>
			<div>
				<h4>测评失败的提交记录</h4>
				<?php
				echoSubmissionsList(
					DB::lor([
						['result_error', '=', 'Judgment Failed'],
						['result_error', '=', 'Judgement Failed'],
					]), 'order by id desc', [], Auth::user()
				);
				?>
			</div>
		<?php elseif ($cur_tab === 'custom-test'): ?>
		<?php $custom_test_deleter->printHTML() ?>
		<?php
			$submissions_pag = new Paginator([
				'col_names' => ['*'],
				'table_name' => 'custom_test_submissions',
				'cond' => '1',
				'tail' => 'order by id asc',
				'page_len' => 5
            ]);
			foreach ($submissions_pag->get() as $submission) {
                $usubm = new UOJCustomTestSubmission($submission);
                $usubm->setProblem();
				echo '<dl class="dl-horizontal">';
				echo '<dt>id</dt>';
				echo '<dd>', "#{$usubm->info['id']}", '</dd>';
				echo '<dt>problem_id</dt>';
				echo '<dd>', $usubm->problem ? '#'.$usubm->problem->publicNumber() : '—', '</dd>';
				echo '<dt>submit time</dt>';
				echo '<dd>', $usubm->info['submit_time'], '</dd>';
				echo '<dt>submitter</dt>';
				echo '<dd>', $usubm->info['submitter'], '</dd>';
				echo '<dt>judge_time</dt>';
				echo '<dd>', $usubm->info['judge_time'], '</dd>';
                echo '</dl>';
                echoJudgerInfo($usubm);
                $usubm->echoContent();
				echoCustomTestSubmissionDetails($usubm->getResult('details'), "submission-{$usubm->info['id']}-details");
			}
		?>
		<?= $submissions_pag->pagination() ?>

		<?php elseif ($cur_tab === 'non-trad-problems'): ?>
		<h2 class="text-center">非传统题列表</h2>
		<?php

		$non_trad_type_map = [];
		
		echoLongTable(['*'], 'problems', "1", 'order by id asc',
			'<tr><th>ID</th><th>标题</th><th>非传统类型</th><tr>',
			function($info) {
				global $non_trad_type_map;

				$problem = new UOJProblem($info);
				echo '<tr>';
				echo '<td>', '#'.$problem->publicNumber(), '</td>';
				echo '<td>', $problem->getLink(), '</td>';
				echo '<td>', $non_trad_type_map[$problem->info['id']], '</td>';
				echo '</tr>';
			}, [
				'echo_full' => true,
				'post_filter' => function(&$info) {
					global $non_trad_type_map;

					$problem = new UOJProblem($info);
					$type = $problem->getNonTraditionalJudgeType();
					$non_trad_type_map[$info['id']] = $type;
					return $type !== false && $type !== 'traditional';
				}
			]);

		?>

		<?php elseif ($cur_tab === 'click-zan'): ?>
		<article class="uoj-article"><p>本站对于一般使用者来说，已经有一定的稳定性；但对于能看到这段话的高权限操作者来说，误操作可能导致网站异常;</p>
		<p>故请管理员共同维护本站。</p>
		<p align="right">2025-9-22 by admin</p>
		<p>日常管理交流贴：<a href="/blog/26">dut-cpc.cn/blog/26</a></p>
		<p align="right">2025-12-24 by admin</p>
		 </article>

		<?php elseif ($cur_tab === 'search'): ?>
		<h2 class="text-center">一周搜索情况</h2>
		<div id="search-distribution-chart-week" style="height: 250px;"></div>
		<script type="text/javascript">
			new Morris.Line({
				element: 'search-distribution-chart-week',
				data: <?= json_encode(DB::selectAll([
                    "select DATE_FORMAT(created_at, '%Y-%m-%d %h:00'), count(*) from search_requests",
                    "where", ["created_at > now() - interval 1 week"],
                    "group by DATE_FORMAT(created_at, '%Y-%m-%d %h:00')"
                ])) ?>,
				xkey: "DATE_FORMAT(created_at, '%Y-%m-%d %h:00')",
				ykeys: ["count(*)"],
				labels: ['number'],
				resize: true
			});
		</script>
	
		<h2 class="text-center">一月搜索情况</h2>
		<div id="search-distribution-chart-month" style="height: 250px;"></div>
		<script type="text/javascript">
			new Morris.Line({
				element: 'search-distribution-chart-month',
				data: <?= json_encode(DB::selectAll([
                    "select DATE_FORMAT(created_at, '%Y-%m-%d'), count(*) from search_requests",
                    "where", ["created_at > now() - interval 1 month"],
                    "group by DATE_FORMAT(created_at, '%Y-%m-%d')"
                ])) ?>,
				xkey: "DATE_FORMAT(created_at, '%Y-%m-%d')",
				ykeys: ["count(*)"],
				labels: ['number'],
				resize: true
			});
		</script>
		
		<?php echoLongTable(['*'], 'search_requests', "1", 'order by id desc',
			'<tr><th>id</th><th>created_at</th><th>remote_addr</th><th>type</th><th>q</th><tr>',
			function($row) {
				echo '<tr>';
				echo '<td>', $row['id'], '</td>';
				echo '<td>', $row['created_at'], '</td>';
				echo '<td>', $row['remote_addr'], '</td>';
				echo '<td>', $row['type'], '</td>';
				echo '<td>', HTML::escape($row['q']), '</td>';
				echo '</tr>';
			}, ['page_len' => 1000])
		?>












<?php elseif ($cur_tab === 'meta'): ?>
    <h4>活跃用户判定标准</h4>
    <p><?= UOJLocale::get('active rule', 'M') ?></p>
    <?php $active_user_rule_form->printHTML() ?>

    <h4>提交频次限制</h4>
    <?php $submission_frequency_form->printHTML() ?>

    <h4>GPU 评测</h4>
    <p class="text-muted">请填写 HTTP 或 HTTPS 根地址，多个地址用分号分隔。使用 HTTP 时，DOJ 到该地址之间的共享令牌、提交代码和题包会明文传输。
        各评测机共用令牌。留空地址或全部不可用时，GPU 提交将返回 Judgment Failed 并注明原因，普通题不受影响。</p>
    <?php $gpu_servers_form->printHTML() ?>
    
    <h4>比赛隔离模式</h4>
    <?php if ($safemode_notice !== null): ?>
        <div class="alert alert-info"><?= HTML::escape($safemode_notice) ?></div>
    <?php endif ?>
    <div class="alert alert-warning">
        开启后，所有非管理员旧登录态会立即失效；非管理员重新登录时必须输入一次性验证码。重新生成验证码也会同步使旧验证码和旧验证登录态失效。
    </div>
    <form method="post" class="form-horizontal">
        <input type="hidden" name="form_safemode" value="1">
        <input type="hidden" name="_token" value="<?= crsf_token() ?>">
        
        <div class="form-group">
            <label for="input-safemode" class="col-sm-2 control-label">安全模式状态</label>
            <div class="col-sm-3">
                <select name="safemode" id="input-safemode" class="form-control">
                    <option value="0" <?= !$safemode_cfg['enabled'] ? 'selected' : '' ?>>关闭</option>
                    <option value="1" <?= $safemode_cfg['enabled'] ? 'selected' : '' ?>>开启</option>
                </select>
            </div>
        </div>
        
        <div class="form-group">
            <div class="text-center" style="text-align: center;">
                <button type="submit" name="submit-safemode" class="btn btn-default">提交</button>
            </div>
        </div>
    </form>

    <div class="panel panel-info">
        <div class="panel-heading">一次性验证码</div>
        <div class="panel-body">
            <p>当前状态：<?= $safemode_cfg['enabled'] ? '<strong class="text-danger">已开启</strong>' : '<strong class="text-muted">已关闭</strong>' ?></p>
            <p>当前验证版本：<?= (int)$safemode_cfg['version'] ?>，当前批次：<?= (int)$safemode_cfg['last_batch_id'] ?>，未使用：<?= (int)$safemode_stats['unused'] ?>，已使用：<?= (int)$safemode_stats['used'] ?></p>
            <p>最近生成时间：<?= $safemode_cfg['last_generated_at'] ? HTML::escape($safemode_cfg['last_generated_at']) : '暂无' ?></p>

            <form method="post" class="form-inline">
                <input type="hidden" name="form_safemode_regen" value="1">
                <input type="hidden" name="_token" value="<?= crsf_token() ?>">
                <div class="form-group">
                    <label for="input-safemode-code-count">生成数量</label>
                    <input type="number" min="1" max="1000" class="form-control" id="input-safemode-code-count" name="safemode_code_count" value="300" />
                </div>
                <button type="submit" class="btn btn-warning">重新生成验证码</button>
            </form>

            <div class="top-buffer-sm"></div>
            <p class="text-muted">下面是当前未使用验证码列表，可直接复制后打印成密码条发放。</p>
            <textarea class="form-control" rows="16" readonly><?= HTML::escape($safemode_code_lines) ?></textarea>
        </div>
    </div>
    
<?php endif ?>





















	</div>
</div>
<?php echoUOJPageFooter() ?>
