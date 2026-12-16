<?php
/**
 * __get() / __set() / __isset() 开发示例：属性访问的"中间层"（懒加载 + 动态属性）
 * 运行：php 05_get_set.php
 *
 * ===== 给 PHP 新手的前置说明 =====
 * 读一个"类外部访问不到"的属性时（不存在 / private / protected），PHP 自动调 __get('属性名')
 * 给这种属性赋值时调 __set('属性名', 值)；isset($obj->属性) 时调 __isset('属性名')
 * -> 的含义：$u->name 读属性，$u->write() 调方法
 * 关联数组：['id' => 7] 这种"键 => 值"的写法；读的时候写 $data['id']
 * is_array / array_key_exists(键, 数组)：判断数组里有没有某个键
 */

class User
{
    // private 属性：类外部直接 $u->data 是拿不到的，所以下面 $u->id 会掉进 __get()
    private $data  = ['id' => 7, 'name' => 'xiaodi'];
    private $posts = null;      // null = 还没查库；第一次访问时再填
    private $queryCount = 0;

    /**
     * 读取不可访问属性时触发
     * @param string $name 被读取的属性名
     */
    public function __get($name)
    {
        if ($name === 'posts') {
            if ($this->posts === null) {
                // === 严格比较：判断 null 只能用 === null
                $this->queryCount++;
                echo "  [__get] 第一次访问 posts -> 查库（第 {$this->queryCount} 次查询）\n";
                // 真实项目里这一行是 SELECT ...；这里用假数据代替
                $this->posts = ['PHP 反序列化入门', 'POP 链构造'];
            } else {
                echo "  [__get] 再次访问 posts -> 直接用缓存，不查库\n";
            }
            return $this->posts;   // return 之后，$u->posts 就拿到这个数组
        }
        // array_key_exists(键, 数组)：判断数组里有没有这个键
        if (array_key_exists($name, $this->data)) {
            echo "  [__get] 从 data 里取 {$name}\n";
            return $this->data[$name];
        }
        // 属性不存在就直接抛异常，比默默返回 null 更容易发现问题（一种设计选择，不是必须）
        throw new OutOfBoundsException("属性 {$name} 不存在");
    }

    /**
     * 给不可访问的属性赋值时触发
     */
    public function __set($name, $value)
    {
        echo "  [__set] 拦截给不存在的属性 {$name} 赋值\n";
        // 把值写进内部数组，而不是让 PHP 生成一个"动态属性"（PHP 8.2 起动态属性弃用）
        $this->data[$name] = $value;
    }

    /**
     * 对不可访问的属性做 isset() / empty() 时触发
     */
    public function __isset($name)
    {
        echo "  [__isset] isset(\${$name})\n";
        // $name 是变量，\${...} 在双引号里会被输出成字面量 $name 这样的文字
        return array_key_exists($name, $this->data);
    }
}

$u = new User();

echo "1) 读私有数组里的字段:\n";
// $u->id：id 不是声明的属性 -> 触发 __get('id') -> 从 $this->data 里取
echo "   id = " . $u->id . ", name = " . $u->name . "\n";

echo "\n2) 懒加载：第一次访问 posts 才查库，第二次不查:\n";
echo "   文章数 = " . count($u->posts) . "\n";
echo "   文章数 = " . count($u->posts) . "\n";

echo "\n3) 给不存在的属性赋值:\n";
$u->nickname = '折酒';   // nickname 没声明 -> 触发 __set('nickname', '折酒')
echo "   nickname = " . $u->nickname . "\n";

echo "\n4) isset:\n";
// var_dump()：打印变量的类型和值，调试常用（输出 bool(true) / bool(false)）
var_dump(isset($u->name), isset($u->notexist));

echo "\n5) 访问真不存在的属性:\n";
try {
    echo $u->avatar;   // __get('avatar') 里找不到 -> throw -> 被下面的 catch 接住
} catch (OutOfBoundsException $e) {
    echo "   抛出: " . $e->getMessage() . "\n";
}
