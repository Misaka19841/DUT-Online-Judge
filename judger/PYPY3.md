# PyPy 3 上线

在 DOJ 的 `/image-bed` 页面选择「压缩包上传」，上传 `pypy3-linux64.zip`。然后在容器内用 root 执行以下命令。

```bash
cd /opt/uoj && git pull --ff-only && bash judger/install-pypy3.sh /archives/pypy3-linux64.zip
```

最后一个参数用上传页返回的路径。脚本直接读取本地 ZIP，安装 PyPy 3 并更新判题器，无需重启容器。
