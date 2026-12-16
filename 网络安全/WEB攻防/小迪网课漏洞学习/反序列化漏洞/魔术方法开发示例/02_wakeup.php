<?php
/**
 * __wakeup() / __sleep() 开发示例：缓存里存对象，反序列化后重建资源
 * 运行：php 02_wakeup.php
 *
 * ===== 给 PHP 新手的前置说明（只列这一课新出现的）=====
 * static 属性   —— 属于"类"而不属于某个对象，所有对象共享一份
 * 类名::$属性   —— 访问静态成员（注意是 :: 不是 ->），如 UserSession::$constructCount
 * self::        —— 在类内部代表"当前这个类自己"
 * serialize()   —— 对象 -> 字符串；unserialize() —— 字符串 -> 对象
 * 字符串里只能存"数据"，存不了数据库连接/文件句柄这种运行中的资源
 */

class FakeDb
{
    public $connected = false;   // 属性带默认值：false 表示还没连上

    // $where 只是一个标签，用来在输出里标明"这次连接是在哪一步建立的"
    public function __construct($where)
    {
        $this->connected = true;
        echo "[FakeDb] 在 {$where} 里建立数据库连接\n";
    }

    public function query($sql)
    {
        echo "[FakeDb] 执行 SQL: {$sql}\n";
        // return 返回一个数组，模拟"查出来两行数据"；真实项目里这里是 PDO 的查询
        return ['xiaodi', 'ergou'];
    }
}

class UserSession
{
    public $username;
    private $db;   // 保存 FakeDb 对象（真实项目里是 PDO）；private 表示类外不能直接访问

    // static 属性：记录"各方法一共被调了几次"，用来验证 unserialize 确实没调 __construct
    // 访问方式：UserSession::$constructCount（类名 + ::）
    public static $constructCount = 0;
    public static $wakeupCount    = 0;

    public function __construct($username)
    {
        self::$constructCount++;   // self:: 代表"当前这个类自己"；++ 是自增 1
        $this->username = $username;
        $this->db = new FakeDb('__construct');
    }

    /**
     * __sleep()：调用 serialize() 把对象压成字符串时，PHP 自动调用
     * 返回值必须是数组：里面写"哪些属性名要保存"
     */
    public function __sleep()
    {
        echo "[__sleep] 触发：只保存 username，不保存 db 连接\n";
        // 只返回 ['username']，所以 db 属性不会出现在序列化字符串里
        // 为什么？因为 db 里是连接资源，就算存了字符串，反序列化也不可能把连接"变"回来
        return ['username'];
    }

    /**
     * __wakeup()：调用 unserialize() 从字符串把对象拼回来时，PHP 自动调用
     */
    public function __wakeup()
    {
        self::$wakeupCount++;
        echo "[__wakeup] 触发：重新建立数据库连接\n";
        // 反序列化出来的对象，$db 是"不存在/未初始化"状态，这里手动 new 一个补上
        $this->db = new FakeDb('__wakeup');
    }

    public function listUsers()
    {
        // 如果 $this->db 是 null（比如没写 __wakeup），这一行会直接 Fatal error
        return $this->db->query('SELECT name FROM users');
    }
}

echo "===== 1. 正常创建对象 =====\n";
$session = new UserSession('xiaodi');
echo "构造方法执行次数: " . UserSession::$constructCount . "\n";

echo "\n===== 2. 序列化（比如存进 Redis / Session 文件）=====\n";
$saved = serialize($session);   // serialize()：对象 -> 字符串；这一步触发 __sleep()
echo "保存的字符串: {$saved}\n";

echo "\n===== 3. 另一个请求里读回来（内存里已经没有原对象了）=====\n";
$restored = unserialize($saved);   // unserialize()：字符串 -> 对象；触发 __wakeup()，不触发 __construct()
echo "username = {$restored->username}\n";
echo "构造方法执行次数: " . UserSession::$constructCount . "（unserialize 不调 __construct）\n";
echo "wakeup 执行次数: " . UserSession::$wakeupCount . "\n";
// implode(分隔符, 数组)：把数组元素用分隔符连成一个字符串
echo "读数据: " . implode(', ', $restored->listUsers()) . "\n";
