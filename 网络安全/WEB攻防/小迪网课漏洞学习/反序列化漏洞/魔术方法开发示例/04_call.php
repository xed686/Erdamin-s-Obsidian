<?php
/**
 * __call() / __callStatic() 开发示例：把"不存在的方法调用"转发给内部对象
 * 这就是 Laravel Facade / Eloquent Model 的核心机制（精简版）
 * 运行：php 04_call.php
 *
 * ===== 给 PHP 新手的前置说明 =====
 * $obj->foo()   调用对象实例的方法
 * Obj::foo()    调用类的静态方法
 * 如果被调的方法在类里不存在，PHP 不会立刻报错，而是看类有没有写：
 *   __call($name, $args)       处理实例调用，$name 是方法名字符串，$args 是参数数组
 *   __callStatic($name, $args) 处理静态调用
 * 会用到的内置函数：
 *   method_exists($obj, 'foo')                   判断对象上有没有名为 foo 的方法
 *   call_user_func_array([$obj, 'foo'], $args)   等价于手动写 $obj->foo(参数1, 参数2...)
 * new static()：在父类方法里会 new 出"实际被调用的那个子类"的对象
 */

class QueryBuilder
{
    private $sql = '';   // 拼出来的 SQL 片段，字符串默认为空

    public function where($col, $val)
    {
        echo "  [QueryBuilder] where({$col}, {$val})\n";
        $this->sql .= " WHERE {$col} = '{$val}'";
        // .= 是"追加拼接"：等价于 $this->sql = $this->sql . " WHERE ..."
        return $this;   // 返回自己，所以可以链式写 ->where(...)->limit(...)
    }

    public function limit($n)
    {
        echo "  [QueryBuilder] limit({$n})\n";
        $this->sql .= " LIMIT {$n}";
        return $this;
    }

    public function get()
    {
        return 'SELECT * FROM users' . $this->sql;
    }
}

class Model
{
    protected $query;   // protected：自己和子类能访问，类外不能

    public function __construct()
    {
        $this->query = new QueryBuilder();
    }

    /**
     * 实例方法不存在时进入这里
     * @param string $name 被调用的方法名
     * @param array  $args 调用时传入的参数（数组形式）
     */
    public function __call($name, $args)
    {
        echo "  [__call] {$name}() 不存在，转发给 QueryBuilder\n";
        // 检查内部对象到底有没有这个方法；没有就抛异常（防止打错字静默成功）
        if (!method_exists($this->query, $name)) {
            // throw new 异常类(消息)：抛出一个异常，外面可以用 try/catch 接住
            throw new BadMethodCallException("方法 {$name} 不存在");
        }
        // [$this->query, $name] 是 callable 数组写法：表示"调用 $this->query 对象的 $name 方法"
        return call_user_func_array([$this->query, $name], $args);
    }

    /**
     * 静态方法不存在时进入这里：User::where(...) 就是静态调用
     */
    public static function __callStatic($name, $args)
    {
        echo "  [__callStatic] 静态调用 {$name}()，先 new 一个实例再转发\n";
        $instance = new static();   // new static()：new 出当前实际调用的类（这里是 User）
        return $instance->$name(...$args);
        // $instance->$name —— 变量当方法名用（$name 的值是 "where"）
        // ...$args         —— 把参数数组"展开"成一个个参数传进去
        // 这一步实例方法还是不存在，所以会再触发上面的 __call()
    }
}

class User extends Model {}   // extends：继承，User 拥有 Model 的全部 public / protected 方法

echo "1) 静态链式调用 User::where('id', 1)->limit(1)->get():\n";
echo "   => " . User::where('id', 1)->limit(1)->get() . "\n";

echo "\n2) 实例调用 \$user->where('name', 'xiaodi')->get():\n";
// 双引号里写 \$user 表示"原样输出 $user"，不把它当变量插值
$user = new User();
echo "   => " . $user->where('name', 'xiaodi')->get() . "\n";

echo "\n3) 方法名打错（真不存在）:\n";
// try { ... } catch (异常类型 $e) { ... }：捕获异常并处理，不让程序直接崩掉
try {
    $user->whree('id', 1);
} catch (BadMethodCallException $e) {
    // $e->getMessage()：取出 throw 时写的那句异常消息
    echo "   捕获到异常: " . $e->getMessage() . "\n";
}
