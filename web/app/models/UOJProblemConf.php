<?php

class UOJProblemConf {
    public array $conf;
    
    static function getFromFile($file_name) {
        $reader = new StrictFileReader($file_name);
        if ($reader->failed()) {
            return -1;
        }

        $conf = [];
        while (!$reader->eof()) {
            $reader->ignoreWhite();
            $key = $reader->readString();
            if ($key === '') {
                break;
            }
            $reader->ignoreWhite();
            $val = $reader->readString();
            if ($val === '') {
                break;
            }

            if (isset($conf[$key])) {
                return -2;
            }
            $conf[$key] = $val;
        }
        $reader->close();
        return new UOJProblemConf($conf);
    }
    
    public function __construct($conf) {
        $this->conf = $conf;
    }

    public function putToFile($file_name) {
        $f = fopen($file_name, 'w');
        foreach ($this->conf as $key => $val) {
            fwrite($f, "{$key} {$val}\n");
        }
        fclose($f);
    }

    public function getVal($key, $default_val) {
        if (is_array($key)) {
            foreach ($key as $k) {
                if (isset($this->conf[$k])) {
                    return $this->conf[$k];
                }
            }
        } else {
            if (isset($this->conf[$key])) {
                return $this->conf[$key];
            }
        }
        return $default_val;
    }

    public function isOn($key) {
		return isset($this->conf[$key]) && $this->conf[$key] == 'on';
    }

    public function gpuError(): ?string {
        if ($this->getNonTraditionalJudgeType() !== 'traditional'
            || (int)$this->getVal('n_subtasks', '0') !== 0 || isset($this->conf['point_score_1'])) {
            return 'AI手撕题库仅支持各测试点等分的普通程序题。';
        }
        if (!in_array($this->getVal('use_builtin_checker', ''), ['ncmp', 'wcmp', 'rcmp4', 'rcmp6', 'rcmp9'], true)) {
            return 'GPU 评测支持的比较器为 ncmp、wcmp、rcmp4、rcmp6 和 rcmp9。';
        }
        $count = $this->getVal('n_tests', '10');
        if (!validateUInt($count) || $count < 1 || $count > 100) {
            return 'GPU 正式测试点数量应在 1 到 100 之间。';
        }
        for ($i = 1; $i <= $count; ++$i) {
            $seconds = $this->getVal(["time_limit_{$i}", 'time_limit'], '10');
            $memory = $this->getVal(["memory_limit_{$i}", 'memory_limit'], '4096');
            if (!is_numeric($seconds) || $seconds <= 0 || $seconds > 60
                || !validateUInt($memory) || $memory < 32 || $memory > 8192) {
                return 'GPU 单点时限需大于 0 且不超过 60 秒，内存限制为 32 到 8192 MiB。';
            }
        }
        return null;
    }

    /**
     * In what way this problem is non-traditional
     */
    public function getNonTraditionalJudgeType() {
        if (!$this->isOn('use_builtin_judger')) {
            return 'custom_judger';
        } elseif ($this->isOn('submit_answer')) {
            return 'submit_answer';
        } elseif ($this->isOn('interaction_mode')) {
            return 'interaction';
        } elseif ($this->isOn('with_implementer')) {
            return 'with_implementer';
        } else {
            return 'traditional';
        }
    }
}
