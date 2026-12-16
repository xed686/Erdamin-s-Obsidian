<?php
/**
 * __destruct() 开发示例：对象销毁时的"收尾工"
 * 真实场景：临时文件清理（本文件）、日志缓冲落盘、释放数据库连接
 * 运行：php 01_destruct.php
 *
 * ===== 给 PHP 新手的前置说明（这一段看不懂就先看这里）=====
 * class         类，相当于"图纸"；用 new 按图纸造出来的叫"对象"
 * public        —— 属性/方法谁都能访问
 * private       —— 只能在这个类内部访问，类外面读不到
 * $this         —— 代表"当前这个对象自己"
 * ->            —— 访问对象的属性或方法，如 $this->path
 * .             —— 字符串拼接（不是加号！）
 * PHP_EOL       —— 换行符（跨平台，Windows 上是 \r\n）
 * echo          —— 往屏幕打印内容
 */

class TempFile
{
    // ===== 属性（对象身上带的"数据"）=====
    // 真实项目里 $path 一般会写成 private；这里故意写 public，方便后面手写攻击用的序列化字符串
    public $path;

    // 文件句柄：fopen() 打开文件后返回的一个"操作凭证"，后面的 fwrite/fclose 都要靠它
    // 类型是 resource（资源），不是普通数字/字符串
    private $handle;

    // [] 表示空数组；这里用来暂存还没写进磁盘的日志行（内存缓冲）
    private $lines = [];

    /**
     * 构造函数：new TempFile() 时自动执行，用来做初始化
     * @param string $prefix 文件名前缀，不传时默认是 'task'
     */
    public function __construct($prefix = 'task')
    {
        // sys_get_temp_dir()：PHP 内置函数，返回当前系统存放临时文件的目录
        //   例如 Windows 下是 C:\Users\Administrator\AppData\Local\Temp
        // DIRECTORY_SEPARATOR：PHP 内置常量，Windows 下是 "\"，Linux/Mac 下是 "/"
        // getmypid()：返回当前 PHP 进程的编号（PID），拼进文件名是为了避免多个进程撞名
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '_' . getmypid() . '.log';

        // fopen(路径, 模式)：打开文件并返回"句柄"
        //   模式 'w' = 写入模式；文件不存在就新建，存在就先清空
        $this->handle = fopen($this->path, 'w');

        echo "[__construct] 创建临时文件: {$this->path}\n";
        // 双引号里的 {$this->path} 会被替换成变量的值（叫"字符串插值"）；\n 是换行
    }

    /**
     * 普通方法：把一行日志塞进内存缓冲
     */
    public function write($line)
    {
        // [] 追加：往数组末尾加一个元素，等价于 array_push($this->lines, $line)
        $this->lines[] = $line;
        echo "[write] 缓冲中: {$line}\n";
    }

    /**
     * 析构函数：对象"没人引用"时由 PHP 自动调用
     * 没人引用的常见场景：unset($obj) 主动销毁 / 给变量重新赋值 / 脚本执行到末尾自动回收
     */
    public function __destruct()
    {
        // count()：PHP 内置函数，数数组里有几个元素
        // 这里用的是 . 拼接而不是 {$...} 插值，两种写法效果一样
        echo "[__destruct] 自动触发：写盘 " . count($this->lines) . " 行 + 关句柄 + 删临时文件\n";

        // is_resource()：判断一个变量是不是"资源"类型（也就是 fclose/fwrite 能用的句柄）
        //   攻击者用 unserialize 造对象时 __construct 没执行，$this->handle 是 null，
        //   所以这个判断会返回 false，直接跳过写盘那一段
        if (is_resource($this->handle)) {
            // foreach：遍历数组，每次把当前元素赋给 $line
            foreach ($this->lines as $line) {
                // fwrite(句柄, 内容)：把内容写进文件
                fwrite($this->handle, $line . PHP_EOL);
            }
            // fclose(句柄)：关闭文件句柄，释放系统资源
            fclose($this->handle);
        }

        // ⚠ 危险点：如果 $this->path 能被攻击者控制，这一句就是"删除任意文件"
        // is_string()：确认是字符串；$this->path !== ''：排除空字符串
        // is_file()：确认这个路径存在且是个普通文件（而不是目录），否则 unlink 会报错
        if (is_string($this->path) && $this->path !== '' && is_file($this->path)) {
            // unlink(路径)：删除文件，等价于系统的"删除"操作
            unlink($this->path);
        }
    }
}

echo "===== 正常用法：开发者的本意 =====\n";
$task = new TempFile('report');     // new：按 TempFile 这张图纸造一个对象 -> 自动跑 __construct
$task->write('任务 1 完成');        // 调普通方法
$task->write('任务 2 完成');
echo "对象要销毁了（unset / 脚本到末尾）...\n";
unset($task);                       // unset()：删除变量，$task 不再指向这个对象
                                    // 对象的引用数变成 0 -> PHP 立刻自动调 __destruct

echo "\n===== 攻击者视角：unserialize 直接造对象 =====\n";
// 下面先造一个"受害文件"，等会儿看它会不会被莫名其妙删掉
$victim = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'important_data.txt';
file_put_contents($victim, '重要数据');  // file_put_contents：一步写文件，比 fopen+fwrite+fclose 省事
echo "受害文件存在吗: " . (file_exists($victim) ? '是' : '否') . "  ({$victim})\n";
// file_exists()：判断文件是否存在
// (条件 ? A : B)：三元运算符，条件为真取 A，为假取 B

// 攻击者完全控制这串字符串，逐个片段拆开看：
//   O:8:"TempFile"      -> 造一个 TempFile 类的对象（8 是类名 TempFile 的长度）
//   :1:{...}            -> 这个对象有 1 个属性
//   s:4:"path"          -> 属性名是 4 个字符的 path
//   s:N:"..."           -> 属性值是 N 个字节的路径（N 用 strlen 算准，算错就解析失败）
// 注意：__construct 根本不会执行，攻击者只塞了一个 path 属性就完事
$payload = sprintf('O:8:"TempFile":1:{s:4:"path";s:%d:"%s";}', strlen($victim), $victim);
// sprintf(格式, ...参数)：按模板生成字符串；%s 按顺序被后面的参数替换，%d 换成整数
// strlen()：数字符串的字节数（不是字符数；中文一个字占 3 字节；英文路径 1 字节 = 1 字符）

echo "payload: {$payload}\n";
$evil = unserialize($payload);      // unserialize()：按字符串把对象"拼回来"
                                    // 这一步只造对象、不跑 __construct；__destruct 要等对象销毁才跑
echo "脚本即将销毁对象，__destruct 会自动跑...\n";
unset($evil);                       // 引用归零 -> 触发 __destruct -> unlink($this->path) -> 删掉受害文件
echo "受害文件存在吗: " . (file_exists($victim) ? '是' : '否') . "\n";
