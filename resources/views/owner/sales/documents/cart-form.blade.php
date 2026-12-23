<form id="cart-review" method="POST" action="{{ route('owner.sales.cart-preview') }}" hidden>
    @csrf
    <input type="hidden" name="review_id" :value="reviewId" :disabled="!reviewChannel">
    <input type="hidden" name="branch_id" value="{{ $branch->id }}">
    <input type="hidden" name="customer_id" :value="customerId">
    <input type="hidden" name="walk_in_name" :value="walkInName">
    <input type="hidden" name="walk_in_phone" :value="walkInPhone">
    <input type="hidden" name="partial" :value="reviewItems.length < cart.length ? 1 : 0">
    <template x-for="(item, index) in reviewItems" :key="item.rowKey">
        <div>
            <input type="hidden" :name="`items[${index}][stamp]`" :value="reviewStamp(item)">
            <input type="hidden" :name="`items[${index}][unit]`" :value="item.product_unit_id">
            <input type="hidden" :name="`items[${index}][qty]`" :value="item.qty">
            <input type="hidden" :name="`items[${index}][price]`" :value="effectiveUnitPrice(item).toFixed(2)">
            <input type="hidden" :name="`items[${index}][discount]`" :value="discountAmount(item)">
        </div>
    </template>
</form>
