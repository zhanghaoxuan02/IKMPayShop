<?php
/**
 * 购物车（基于 Session，不落库）
 * ------------------------------------------------------------
 * 结构：$_SESSION['cart'] = [ 商品ID => 数量 ]
 */
declare(strict_types=1);

namespace App\Services;

use App\Database;

final class Cart
{
    private const SESSION_KEY = 'cart';

    /** @return array<int,int> 商品ID => 数量 */
    public static function raw(): array
    {
        $cart = $_SESSION[self::SESSION_KEY] ?? [];
        $clean = [];
        foreach ($cart as $productId => $qty) {
            $productId = (int) $productId;
            $qty = (int) $qty;
            if ($productId > 0 && $qty > 0) {
                $clean[$productId] = $qty;
            }
        }
        return $clean;
    }

    /**
     * 加入购物车
     * @return array{ok:bool,message:string}
     */
    public static function add(int $productId, int $qty = 1): array
    {
        $qty = max(1, $qty);
        $pdo  = Database::pdo();

        $stmt = $pdo->prepare('SELECT id, name, status FROM products WHERE id = ?');
        $stmt->execute([$productId]);
        $product = $stmt->fetch();

        if (!$product || (int) $product['status'] !== 1) {
            return ['ok' => false, 'message' => '商品不存在或已下架'];
        }

        $cart    = self::raw();
        $current = $cart[$productId] ?? 0;
        $want    = $current + $qty;

        $stockStmt = $pdo->prepare('SELECT COUNT(*) FROM cards WHERE product_id = ? AND status = 0');
        $stockStmt->execute([$productId]);
        $stock = (int) $stockStmt->fetchColumn();

        if ($stock <= 0) {
            return ['ok' => false, 'message' => '该商品暂时缺货'];
        }
        if ($want > $stock) {
            return ['ok' => false, 'message' => "库存不足，当前仅剩 {$stock} 件"];
        }

        $cart[$productId] = $want;
        $_SESSION[self::SESSION_KEY] = $cart;

        return ['ok' => true, 'message' => '已加入购物车'];
    }

    /** 直接设置数量；数量 <= 0 视为移除 */
    public static function setQty(int $productId, int $qty): void
    {
        $cart = self::raw();
        if ($qty <= 0) {
            unset($cart[$productId]);
        } else {
            $cart[$productId] = $qty;
        }
        $_SESSION[self::SESSION_KEY] = $cart;
    }

    public static function remove(int $productId): void
    {
        $cart = self::raw();
        unset($cart[$productId]);
        $_SESSION[self::SESSION_KEY] = $cart;
    }

    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /** 购物车内商品总件数 */
    public static function count(): int
    {
        return array_sum(self::raw());
    }

    /**
     * 购物车明细：关联商品信息，自动剔除已下架/已删除的商品
     * @return array<int,array<string,mixed>> 每行含 id,name,price,quantity,subtotal,stock
     */
    public static function detail(): array
    {
        $cart = self::raw();
        if ($cart === []) {
            return [];
        }

        $pdo = Database::pdo();
        $rows = [];
        $stale = [];

        foreach ($cart as $productId => $qty) {
            $stmt = $pdo->prepare(
                'SELECT p.*, (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 0) AS stock
                 FROM products p WHERE p.id = ?'
            );
            $stmt->execute([$productId]);
            $product = $stmt->fetch();

            if (!$product || (int) $product['status'] !== 1) {
                $stale[] = $productId; // 商品已失效，稍后从购物车移除
                continue;
            }

            $stock = (int) $product['stock'];
            if ($stock > 0 && $qty > $stock) {
                $qty = $stock;        // 库存变少时自动下调数量
                $cart[$productId] = $qty;
            }

            $price = (float) $product['price'];
            $rows[] = [
                'id'        => (int) $product['id'],
                'name'      => $product['name'],
                'subtitle'  => $product['subtitle'],
                'image_url' => $product['image_url'],
                'price'     => $price,
                'quantity'  => $qty,
                'subtotal'  => round($price * $qty, 2),
                'stock'     => $stock,
            ];
        }

        // 清理失效商品
        foreach ($stale as $productId) {
            unset($cart[$productId]);
        }
        if ($stale !== [] || $cart !== self::raw()) {
            $_SESSION[self::SESSION_KEY] = $cart;
        }

        return $rows;
    }

    /**
     * 购物车合计金额
     * @param array<int,array<string,mixed>>|null $rows
     */
    public static function total(?array $rows = null): float
    {
        $rows = $rows ?? self::detail();
        $total = 0.0;
        foreach ($rows as $row) {
            $total += (float) $row['subtotal'];
        }
        return round($total, 2);
    }
}
