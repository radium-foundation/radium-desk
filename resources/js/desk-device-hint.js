export const deskDeviceHint = () => {
    try {
        const coarse = window.matchMedia('(pointer: coarse)').matches === true;
        const shortSide = Math.min(window.screen.width, window.screen.height);

        return coarse && shortSide < 1024 ? 'mobile' : 'desktop';
    } catch (error) {
        return 'desktop';
    }
};
