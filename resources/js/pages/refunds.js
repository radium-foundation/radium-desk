import { initRefundRequestForm } from '../workspace/refund-request-form';
import { initRefundReviewDrawer } from '../refund-review-drawer';

document.addEventListener('DOMContentLoaded', () => {
    initRefundRequestForm(document);
    initRefundReviewDrawer();
});
