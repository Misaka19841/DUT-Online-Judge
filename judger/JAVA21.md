# Java 21 上线

在 DOJ 的 `/image-bed` 页面选择「压缩包上传」，上传 `java21-linux64.zip`。在 x86_64 判题容器内用 root 执行下列命令，末尾的参数换成上传页实际返回的路径。

```bash
cd /opt/uoj && git pull --ff-only && bash judger/install-java21.sh /archives/java21-linux64.zip
```

安装脚本从本地读取 ZIP，校验内层压缩包的 SHA-256，把 Java 环境放入 `/opt/doj-java21-21.0.13.1.2`。它会先编译新判题器并在沙箱中校验 Java 21，再替换判题程序。无需切换系统默认 Java 或重启容器。可单独运行 `bash judger/test-java21.sh` 复查已安装的判题器。

CPU 新提交提供 Java 11 和 Java 21。历史提交保留原语言标签和筛选。安装不会触发重测。今后主动重测 Java 8 和 Java 17 的提交时会使用 Java 21，旧题包中的对应源码和运行类型也按 Java 21 处理。GPU 语言列表保持原样。

## 安装包

ZIP 中只有 `doj-java21-21.0.13.1.2.tar.xz`，由 [Amazon Corretto 21 Linux x64](https://docs.aws.amazon.com/corretto/latest/corretto-21-ug/downloads-list.html) 的 `21.0.13.1.2` 版本通过 [jlink](https://docs.oracle.com/en/java/javase/21/docs/specs/man/jlink.html) 生成。包含 Java SE、javac、常用扩展模块和随附许可文件。整个 ZIP 的 SHA-256 为 `dd783c1080d98ef4086020f8cf25c3522a65e7921b5934cd3037ca395a4ccdb6`。
