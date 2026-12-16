<?php
/**
 * __invoke() 开发示例：把对象当成"带状态的函数"用
 * 运行：php 06_invoke.php
 *
 * ===== 给 PHP 新手的前置说明 =====
 * 回调（callback）：把"一段可执行的逻辑"当参数传给别的函数，
 *   比如 array_filter 的第二个参数、usort 的第二个参数
 * 只要类里定义了 __invoke()，这个类的对象就能像函数一样写：$validator('abc')
 * 好处：能带构造参数（$this->min），比闭包清楚，也方便做依赖注入和单元测试
 * 用到的内置函数：
 *   array_filter(数组, 回调)  对每个元素跑回调，留下回调返回 true 的元素（原键名保留）
 *   usort(数组, 比较回调)     用回调决定排序；回调接收两个元素，返回负数/0/正数
 *   var_dump()                打印值的类型和内容（调试用）
 */

class MinLength
{
    private $min;   // 校验规则：最小长度

    public function __construct($min)
    {
        $this->min = $min;   // 状态（参数）在构造时注入
    }

    /**
     * 当 $validator('abc') 这样被调用时触发
     * @param mixed $value 要校验的值
     * @return bool 通过返回 true，不通过返回 false
     */
    public function __invoke($value)
    {
        // is_string()：不是字符串直接判失败
        // strlen($value) >= $this->min：长度够不够
        return is_string($value) && strlen($value) >= $this->min;
        // && 是"逻辑与"：两边都为真，整个表达式才为真
    }
}

class ByLength
{
    /**
     * usort 要求比较函数接收两个参数
     * 返回值含义：负数 = $a 排在前面，0 = 相等，正数 = $b 排在前面
     */
    public function __invoke($a, $b)
    {
        return strlen($a) - strlen($b);
    }
}

$inputs    = ['ab', 'xiaodi', '123456', 'php'];   // [] 是数组字面量
$validator = new MinLength(4);

// 1) 直接当回调传给 array_filter：
//    array_filter 会依次调用 $validator('ab')、$validator('xiaodi')、$validator('123456')、$validator('php')
//    等价于写 array_filter($inputs, function($v) { return strlen($v) >= 4; })，但对象写法能带参数
$valid = array_filter($inputs, $validator);
// implode(分隔符, 数组)：把数组元素用分隔符连成一个字符串
echo "长度 >= 4 的通过: " . implode(', ', $valid) . "\n";

// 2) 直接当函数调用（对象名后面加括号）
var_dump($validator('abc'), $validator('abcd'));

// 3) usort：比较函数也能是对象
$list = ['xiaodi', 'php', 'deserialization'];
usort($list, new ByLength());
echo "按长度排序: " . implode(', ', $list) . "\n";
